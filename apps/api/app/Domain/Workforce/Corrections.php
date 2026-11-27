<?php

namespace App\Domain\Workforce;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Money;
use App\Support\Notifier;
use App\Support\Outbox;
use App\Support\PayrollHash;
use App\Support\Tz;
use App\Support\Versioning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Attendance correction workflow (specification section 8): the employee proposes corrected
 * timestamps and a reason, the manager validates, HR approves or rejects. Approval never edits the
 * original events — it inserts CORRECTION-sourced events linked to the correction, bumps the day's
 * revision and recomputes the daily summary. A correction inside a locked payroll period never
 * rewrites paid data: it is flagged, payroll is notified and, when an open run exists for a later
 * period, a PROPOSED adjustment is added there linked to the original component.
 */
final class Corrections
{
    private const LOCKED_STATES = ['LOCKED', 'EXPORTED', 'PAID'];

    public function __construct(private readonly AttendanceSummaries $summaries) {}

    /* ------------------------------------------------------------------ presentation & access */

    /** @param array<string,string> $names employee id => display name */
    public function row(AttendanceCorrection $correction, array $names = []): array
    {
        return $correction->toApi() + [
            'employeeName' => $names[$correction->employee_id] ?? Access::name($correction->employee_id),
            'canValidate' => $correction->status === 'PROPOSED' && $this->mayValidate($correction),
            'canApprove' => $correction->status === 'MANAGER_VALIDATED' && $this->mayApprove($correction),
        ];
    }

    /** Capability and relationship to validate (state is checked separately). Never the employee's own. */
    public function mayValidate(AttendanceCorrection $correction): bool
    {
        $me = Ctx::employeeId();

        return $correction->employee_id !== $me && Authz::can('attendance.recommend')
            && (Access::isManagerOf($me, $correction->employee_id) || Authz::canSeeEmployee('attendance.read', $correction->employee_id));
    }

    public function mayApprove(AttendanceCorrection $correction): bool
    {
        return $correction->employee_id !== Ctx::employeeId() && Authz::can('attendance.approve')
            && Authz::canSeeEmployee('attendance.read', $correction->employee_id);
    }

    public function visible(AttendanceCorrection $correction): bool
    {
        $me = Ctx::employeeId();

        return ($me !== null && $correction->employee_id === $me)
            || Authz::canSeeEmployee('attendance.read', $correction->employee_id)
            || Access::isManagerOf($me, $correction->employee_id);
    }

    /* ------------------------------------------------------------------ payroll lock */

    /**
     * The payroll period containing the date when its current (non-superseded) run is locked.
     *
     * @return array{0:PayrollPeriod,1:PayrollRun}|null
     */
    public function lockedPayroll(string $date): ?array
    {
        $periods = PayrollPeriod::query()->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->orderBy('start_date')->get();
        foreach ($periods as $period) {
            $run = PayrollRun::query()->where('period_id', $period->id)->whereNull('superseded_at')->orderByDesc('revision')->first();
            if ($run !== null && in_array($run->state, self::LOCKED_STATES, true)) {
                return [$period, $run];
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------ propose */

    /** @param array{businessDate?:mixed,proposedCheckIn?:mixed,proposedCheckOut?:mixed,reason?:mixed} $data */
    public function propose(string $employeeId, array $data): AttendanceCorrection
    {
        $date = is_string($data['businessDate'] ?? null) ? $data['businessDate'] : '';
        $reason = trim((string) ($data['reason'] ?? ''));
        $errors = [];

        $validDate = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;
        if (! $validDate) {
            $errors['businessDate'] = 'Choose the day to correct.';
        } elseif ($date > Tz::today()) {
            $errors['businessDate'] = "You can't correct a future day.";
        }

        $times = [];
        foreach (['proposedCheckIn', 'proposedCheckOut'] as $field) {
            $value = $data[$field] ?? null;
            if ($value === null || $value === '') {
                $times[$field] = null;

                continue;
            }
            try {
                $times[$field] = Carbon::parse((string) $value)->utc()->startOfSecond();
            } catch (\Throwable) {
                $times[$field] = null;
                $errors[$field] = 'Use an RFC 3339 timestamp.';
            }
        }
        [$checkIn, $checkOut] = [$times['proposedCheckIn'], $times['proposedCheckOut']];
        if ($checkIn === null && $checkOut === null && ! isset($errors['proposedCheckIn']) && ! isset($errors['proposedCheckOut'])) {
            $errors['proposedCheckIn'] = 'Propose a corrected check-in and/or check-out time.';
        }
        if ($checkIn !== null && $checkOut !== null && $checkOut->lessThanOrEqualTo($checkIn)) {
            $errors['proposedCheckOut'] = 'Check-out must be after check-in.';
        }
        if ($validDate) {
            // Proposed times must belong to the day being corrected (an overnight shift may end on the next day).
            $dayStart = Tz::zonedToUtc($date, '00:00', Ctx::timezone());
            $earliest = $dayStart->copy()->subHours(12);
            $latest = $dayStart->copy()->addHours(48);
            $soon = now()->addMinutes(5);
            foreach (['proposedCheckIn' => $checkIn, 'proposedCheckOut' => $checkOut] as $field => $time) {
                if ($time === null || isset($errors[$field])) {
                    continue;
                }
                if ($time->lessThan($earliest) || $time->greaterThanOrEqualTo($latest)) {
                    $errors[$field] = 'The time must fall on or next to the day being corrected.';
                } elseif ($time->greaterThan($soon)) {
                    $errors[$field] = "The time can't be in the future.";
                }
            }
        }
        if (mb_strlen($reason) < 10) {
            $errors['reason'] = 'Explain the correction (at least 10 characters).';
        }

        return DB::transaction(function () use ($employeeId, $date, $validDate, $checkIn, $checkOut, $reason, $errors) {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first() ?? Api::notFound('Employee not found.');
            if ($validDate && AttendanceCorrection::query()->where('employee_id', $employee->id)->whereDate('business_date', $date)
                ->whereIn('status', ['PROPOSED', 'MANAGER_VALIDATED'])->exists()) {
                $errors['businessDate'] = 'A correction for this day is already pending.';
            }
            if ($errors) {
                Api::validation($errors);
            }

            $correction = AttendanceCorrection::query()->create([
                'employee_id' => $employee->id,
                'business_date' => $date,
                'revision' => 1,
                'proposed_check_in' => $checkIn,
                'proposed_check_out' => $checkOut,
                'reason' => $reason,
                'status' => 'PROPOSED',
                'affects_locked_payroll' => $this->lockedPayroll($date) !== null,
            ]);
            Notifier::employee($employee->manager_id, 'CORRECTION', 'Correction to validate',
                "{$employee->display_name} proposed an attendance correction for {$date}.", '/attendance/approvals');
            Audit::log('attendance.correction.propose', 'AttendanceCorrection', $correction->id, ['reason' => $reason, 'after' => ['businessDate' => $date]]);

            return $correction->refresh();
        });
    }

    /* ------------------------------------------------------------------ decide */

    public function decide(string $id, string $decision, ?string $reason): AttendanceCorrection
    {
        $reason = $reason !== null ? trim($reason) : null;
        $reason = $reason === '' ? null : $reason;

        return DB::transaction(function () use ($id, $decision, $reason) {
            $correction = AttendanceCorrection::query()->whereKey($id)->lockForUpdate()->first();
            if ($correction === null || ! $this->visible($correction)) {
                Api::notFound('Correction not found.');
            }
            if ($decision === 'REJECT' && ($reason === null || mb_strlen($reason) < 3)) {
                Api::validation(['reason' => 'Give a reason for rejecting.']);
            }
            $me = Ctx::employeeId();
            $name = Access::name($correction->employee_id);
            $date = $correction->business_date->toDateString();

            switch ($decision) {
                case 'VALIDATE':
                    if (! $this->mayValidate($correction)) {
                        Api::forbidden("You can't validate this correction.");
                    }
                    if ($correction->status !== 'PROPOSED') {
                        Api::invalidTransition('Only a proposed correction can be validated.');
                    }
                    $correction->forceFill(['status' => 'MANAGER_VALIDATED', 'manager_decision_by' => $me, 'manager_decision_at' => now()]);
                    Notifier::role('HR', 'CORRECTION', 'Correction awaiting HR', "{$name}'s correction for {$date} was validated.", '/attendance/approvals');
                    break;

                case 'APPROVE':
                    if (! $this->mayApprove($correction)) {
                        Api::forbidden("You can't approve this correction.");
                    }
                    if ($correction->status === 'PROPOSED') {
                        Api::invalidTransition('A manager must validate before HR approval.');
                    }
                    if ($correction->status !== 'MANAGER_VALIDATED') {
                        Api::invalidTransition('This correction has already been decided.');
                    }
                    $this->approve($correction, $me, $date);
                    break;

                case 'REJECT':
                    $asManager = $this->mayValidate($correction);
                    $asHr = $this->mayApprove($correction);
                    if (! $asManager && ! $asHr) {
                        Api::forbidden("You can't decide on this correction.");
                    }
                    if (! ($correction->status === 'PROPOSED' && $asManager) && ! ($correction->status === 'MANAGER_VALIDATED' && $asHr)) {
                        Api::invalidTransition($correction->status === 'PROPOSED' ? 'A manager must validate or reject this correction first.' : 'This correction has already been decided.');
                    }
                    $correction->forceFill($correction->status === 'PROPOSED'
                        ? ['manager_decision_by' => $me, 'manager_decision_at' => now()]
                        : ['hr_decision_by' => $me, 'hr_decision_at' => now()]);
                    $correction->status = 'REJECTED';
                    Notifier::employee($correction->employee_id, 'CORRECTION', 'Attendance correction rejected', (string) $reason, '/attendance');
                    break;

                default:
                    Api::validation(['decision' => 'Unknown decision.']);
            }

            $correction->decision_reason = $reason;
            $correction->save();
            Audit::log('attendance.correction.'.strtolower($decision), 'AttendanceCorrection', $correction->id, [
                'reason' => $reason,
                'after' => ['status' => $correction->status, 'affectsLockedPayroll' => (bool) $correction->affects_locked_payroll],
            ]);

            return $correction;
        });
    }

    private function approve(AttendanceCorrection $correction, ?string $approverId, string $date): void
    {
        $before = $this->summaries->compute($correction->employee_id, $date);

        // New revision: the originals stay untouched, the corrected interval is appended.
        $previous = (int) AttendanceCorrection::query()->where('employee_id', $correction->employee_id)
            ->whereDate('business_date', $date)->where('status', 'APPROVED')->max('revision');
        $received = now()->utc()->startOfSecond();
        foreach (['CHECK_IN' => $correction->proposed_check_in, 'CHECK_OUT' => $correction->proposed_check_out] as $kind => $at) {
            if ($at === null) {
                continue;
            }
            AttendanceEvent::query()->create([
                'employee_id' => $correction->employee_id,
                'kind' => $kind,
                'occurred_at' => $at,
                'received_at' => $received,
                'source' => 'CORRECTION',
                'correction_id' => $correction->id,
                'flags' => ['CORRECTION'],
            ]);
        }

        $locked = $this->lockedPayroll($date);
        $correction->forceFill([
            'status' => 'APPROVED',
            'revision' => max(1, $previous) + 1,
            'hr_decision_by' => $approverId,
            'hr_decision_at' => now(),
            'affects_locked_payroll' => $locked !== null,
        ]);
        $correction->save();

        $after = $this->summaries->recompute($correction->employee_id, $date)->toApi();
        Outbox::emit('attendance.recompute', ['employeeId' => $correction->employee_id, 'from' => $date, 'to' => $date]);

        $adjusted = false;
        if ($locked !== null) {
            [$period, $run] = $locked;
            $delta = (int) $after['creditedMinutes'] - (int) $before['creditedMinutes'];
            $adjusted = $this->proposeAdjustment($correction, $period, $run, $delta, $approverId) !== null;
            Notifier::role('PAYROLL', 'CORRECTION', 'Correction affects locked payroll',
                Access::name($correction->employee_id)."'s attendance for {$date} was corrected after {$period->label} payroll was locked. "
                .($adjusted ? 'A proposed adjustment was added to the next open run for review.' : 'No open later run was found; review an adjustment or a controlled reopening.'),
                '/payroll');
        }

        Notifier::employee($correction->employee_id, 'CORRECTION', 'Attendance correction approved',
            $locked !== null
                ? "Your {$date} correction was approved. The payroll period is locked, so a proposed adjustment goes to the next period."
                : "Your {$date} correction was approved and daily totals recomputed.",
            '/attendance');
    }

    /**
     * Add a PROPOSED adjustment to the open (draft or under review) run of the earliest later period
     * that already has a line for the employee. The locked run, its lines and its payslips are never
     * touched. Returns null when there is no such run — the correction is then only flagged.
     */
    private function proposeAdjustment(AttendanceCorrection $correction, PayrollPeriod $lockedPeriod, PayrollRun $lockedRun, int $deltaMinutes, ?string $proposerId): ?PayComponent
    {
        if ($proposerId === null) {
            return null;
        }
        $date = $correction->business_date->toDateString();
        $laterPeriods = PayrollPeriod::query()->whereDate('start_date', '>', $lockedPeriod->end_date->toDateString())->orderBy('start_date')->get();
        foreach ($laterPeriods as $period) {
            $run = PayrollRun::query()->where('period_id', $period->id)->whereNull('superseded_at')
                ->whereIn('state', ['DRAFT', 'UNDER_REVIEW'])->orderByDesc('revision')->lockForUpdate()->first();
            $line = $run ? PayrollLine::query()->where('run_id', $run->id)->where('employee_id', $correction->employee_id)->first() : null;
            if ($line === null) {
                continue;
            }

            // Link to the original (locked) component so the adjustment is traceable to what was paid.
            $originalLine = PayrollLine::query()->where('run_id', $lockedRun->id)->where('employee_id', $correction->employee_id)->first();
            $original = $originalLine
                ? (PayComponent::query()->where('line_id', $originalLine->id)->where('category', 'BASE')->orderBy('created_at')->orderBy('id')->value('id') ?? $originalLine->id)
                : null;

            // Indicative amount only: payroll reviews and decides every proposed component.
            $amount = '0.00';
            $unitRate = null;
            $wage = $originalLine?->wage_snapshot ?? [];
            $rate = isset($wage['baseRate']) && Money::isValid((string) $wage['baseRate']) ? (string) $wage['baseRate'] : null;
            if ($deltaMinutes > 0 && $rate !== null) {
                $perMinute = match ($wage['basis'] ?? null) {
                    'HOURLY' => Money::div($rate, 60),
                    'MONTHLY' => (int) $originalLine->scheduled_minutes > 0 ? Money::div($rate, (int) $originalLine->scheduled_minutes) : null,
                    default => null,
                };
                if ($perMinute !== null) {
                    $unitRate = Money::fixed($perMinute, 4);
                    $amount = Money::fixed(Money::mul($perMinute, $deltaMinutes), 2);
                }
            }

            $component = PayComponent::query()->create([
                'line_id' => $line->id,
                'category' => 'ADJUSTMENT',
                'description' => "Attendance correction for {$date} ({$lockedPeriod->label}, locked) — proposed adjustment",
                'quantity' => ($deltaMinutes >= 0 ? '+' : '').$deltaMinutes.' min',
                'unit_rate' => $unitRate,
                'amount' => $amount,
                'status' => 'PROPOSED',
                'proposed_by' => $proposerId,
                'evidence' => "Approved attendance correction {$correction->id} for {$date}; credited minutes changed by {$deltaMinutes}. Review the amount before approving.",
                'correction_of' => $original,
            ]);

            // The open run's inputs changed: keep its derived state honest so a stale approval cannot pass.
            $invalidate = ['App\\Domain\\Payroll\\RunState', 'invalidate'];
            if (is_callable($invalidate)) {
                $invalidate($run, $period, 'Attendance correction adjustment proposed');
            } else {
                $exceptions = $line->exceptions ?? [];
                if (! in_array('Unapproved component pending', $exceptions, true)) {
                    $line->forceFill(['exceptions' => [...$exceptions, 'Unapproved component pending']])->save();
                }
                $run->input_hash = PayrollHash::forRun($run);
                Versioning::bump($run);
                $run->save();
            }
            Audit::log('payroll.component.propose', 'PayComponent', $component->id, [
                'reason' => "Attendance correction {$correction->id} in a locked period",
                'after' => ['category' => 'ADJUSTMENT', 'runId' => $run->id, 'correctionOf' => $original, 'minutes' => $deltaMinutes],
            ]);

            return $component;
        }

        return null;
    }
}
