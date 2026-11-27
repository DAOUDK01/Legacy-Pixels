<?php

namespace App\Domain\Workforce;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyVersion;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Outbox;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;

/**
 * Leave requests and the leave ledger (specification section 9).
 *
 * States: Draft -> Pending -> Approved | Rejected; Pending may be Withdrawn; approved future leave may be
 * Cancelled by HR with a reason. The balance is never stored: it is always the sum of ledger deltas.
 * Approval reserves (future) or consumes (current/past) entitlement in the same transaction as the
 * state change, serialized on the employee row, so competing requests can never overspend a balance.
 * Notes and documents are returned only to HR and the employee; colleagues see availability only.
 */
final class Leave
{
    public const MAX_DAYS = 93;

    /* ------------------------------------------------------------------ balances */

    /** @return list<array{type:array,entitledMinutes:int,usedMinutes:int,reservedMinutes:int,adjustmentMinutes:int,availableMinutes:int,pendingMinutes:int}> */
    public function balances(string $employeeId): array
    {
        $sums = [];
        foreach (LeaveLedgerEntry::query()->where('employee_id', $employeeId)->get(['type_id', 'entry_type', 'delta_minutes']) as $entry) {
            $sums[$entry->type_id][$entry->entry_type] = ($sums[$entry->type_id][$entry->entry_type] ?? 0) + (int) $entry->delta_minutes;
        }
        $pending = [];
        foreach (LeaveRequest::query()->where('employee_id', $employeeId)->where('status', 'PENDING')->get(['type_id', 'requested_minutes']) as $request) {
            $pending[$request->type_id] = ($pending[$request->type_id] ?? 0) + (int) $request->requested_minutes;
        }

        $out = [];
        foreach (LeaveType::query()->orderBy('name')->orderBy('id')->get() as $type) {
            $by = $sums[$type->id] ?? [];
            $pick = static fn (array $kinds) => array_sum(array_intersect_key($by, array_flip($kinds)));
            $out[] = [
                'type' => $type->toApi(),
                'entitledMinutes' => $pick(['ENTITLEMENT', 'ACCRUAL', 'CARRYOVER']),
                'usedMinutes' => -$pick(['USE']),
                'reservedMinutes' => -$pick(['RESERVE']),
                'adjustmentMinutes' => $pick(['ADJUSTMENT', 'REVERSAL']),
                'availableMinutes' => array_sum($by),
                'pendingMinutes' => $pending[$type->id] ?? 0,
            ];
        }

        return $out;
    }

    /** Balance of one leave type: the sum of its ledger deltas. */
    public function available(string $employeeId, string $typeId): int
    {
        return (int) LeaveLedgerEntry::query()->where('employee_id', $employeeId)->where('type_id', $typeId)->sum('delta_minutes');
    }

    /**
     * Working minutes a request covers, resolved against the employee's shifts: holidays and
     * unscheduled days contribute nothing, an overnight shift counts on its start date.
     */
    public function workingMinutes(Employee $employee, string $start, string $end, ?int $partial = null): int
    {
        $shifts = new Shifts;
        $holidays = [];
        foreach (Holiday::query()->whereDate('date', '>=', $start)->whereDate('date', '<=', $end)->get(['date']) as $holiday) {
            $holidays[$holiday->date->toDateString()] = true;
        }
        // Employees with no assigned shift at all fall back to the leave policy's standard weekday.
        $unassigned = $shifts->assignedTemplate($employee->id, $employee->team_id, $start) === null
            && $shifts->assignedTemplate($employee->id, $employee->team_id, $end) === null;
        $standard = (int) PolicyVersion::value('LEAVE', 'standardDayMinutes', 480);

        $total = 0;
        $days = 0;
        for ($date = $start; $date <= $end && $days < self::MAX_DAYS; $date = Tz::addDays($date, 1), $days++) {
            if (isset($holidays[$date])) {
                continue;
            }
            $schedule = $shifts->scheduleFor($employee->id, $employee->team_id, $date);
            if ($schedule !== null) {
                $total += Shifts::paidMinutes($schedule);
            } elseif ($unassigned && in_array(Tz::weekday($date), [1, 2, 3, 4, 5], true)) {
                $total += $standard;
            }
        }

        return $partial ? min($partial, $total) : $total;
    }

    /* ------------------------------------------------------------------ presentation & access */

    public function isHr(): bool
    {
        return Authz::can('leave.approve');
    }

    /** Manager of the employee with the recommend capability; a manager's own request needs another approver. */
    public function mayRecommend(LeaveRequest $request): bool
    {
        $me = Ctx::employeeId();

        return $me !== null && $request->employee_id !== $me && Authz::can('leave.recommend') && Access::isManagerOf($me, $request->employee_id);
    }

    public function mayDecide(LeaveRequest $request): bool
    {
        return $this->isHr() && $request->employee_id !== Ctx::employeeId();
    }

    public function visible(LeaveRequest $request): bool
    {
        $me = Ctx::employeeId();

        return ($me !== null && $request->employee_id === $me)
            || Authz::canSeeEmployee('leave.read', $request->employee_id)
            || Access::isManagerOf($me, $request->employee_id);
    }

    /**
     * @param  array<string,string>  $names  employee id => display name
     * @param  array<string,string>  $typeNames  leave type id => name
     */
    public function row(LeaveRequest $request, array $names = [], array $typeNames = []): array
    {
        $me = Ctx::employeeId();
        $own = $me !== null && $request->employee_id === $me;
        $hr = $this->isHr();
        $restricted = $own || $hr; // the note and documents are restricted to HR and the employee

        return $request->toApi($restricted) + [
            'noteHidden' => ! $restricted && $request->note !== null && $request->note !== '',
            'employeeName' => $names[$request->employee_id] ?? Access::name($request->employee_id),
            'typeName' => $typeNames[$request->type_id] ?? (string) (LeaveType::query()->whereKey($request->type_id)->value('name') ?? 'Leave'),
            'canRecommend' => $request->status === 'PENDING' && $request->manager_decision === null && $this->mayRecommend($request),
            'canDecide' => $request->status === 'PENDING' && $this->mayDecide($request),
            'canWithdraw' => $own && in_array($request->status, ['PENDING', 'DRAFT'], true),
            'canCancel' => $request->status === 'APPROVED' && $this->mayDecide($request) && $request->start_date->toDateString() > Tz::today(),
        ];
    }

    /** Team calendar entry for a colleague: availability only — no type, note, document or decision detail. */
    public function availabilityRow(LeaveRequest $request, array $names = []): array
    {
        return array_filter([
            'id' => $request->id,
            'employeeId' => $request->employee_id,
            'startDate' => $request->start_date->toDateString(),
            'endDate' => $request->end_date->toDateString(),
            'partialMinutes' => $request->partial_minutes ? (int) $request->partial_minutes : null,
            'hasDocument' => false,
            'status' => $request->status,
            'createdAt' => Api::ts($request->created_at),
            'noteHidden' => false,
            'employeeName' => $names[$request->employee_id] ?? Access::name($request->employee_id),
            'typeName' => 'Unavailable',
            'canRecommend' => false,
            'canDecide' => false,
            'canWithdraw' => false,
            'canCancel' => false,
        ], static fn ($value) => $value !== null);
    }

    /* ------------------------------------------------------------------ create */

    /** @param array{typeId?:mixed,startDate?:mixed,endDate?:mixed,partialMinutes?:mixed,note?:mixed,hasDocument?:mixed,submit?:mixed} $data */
    public function create(string $employeeId, array $data): LeaveRequest
    {
        $start = is_string($data['startDate'] ?? null) ? $data['startDate'] : '';
        $end = is_string($data['endDate'] ?? null) ? $data['endDate'] : '';
        $submit = filter_var($data['submit'] ?? false, FILTER_VALIDATE_BOOL);
        $hasDocument = filter_var($data['hasDocument'] ?? false, FILTER_VALIDATE_BOOL);
        $partial = $data['partialMinutes'] ?? null;
        $note = trim((string) ($data['note'] ?? ''));
        $isDate = static fn (string $value) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;

        return DB::transaction(function () use ($employeeId, $data, $start, $end, $submit, $hasDocument, $partial, $note, $isDate) {
            // Serialize the employee's requests so the overlap check cannot be raced.
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first() ?? Api::notFound('Employee not found.');
            $type = is_string($data['typeId'] ?? null) ? LeaveType::query()->find($data['typeId']) : null;

            $errors = [];
            if ($type === null) {
                $errors['typeId'] = 'Choose a leave type.';
            }
            if (! $isDate($start)) {
                $errors['startDate'] = 'Choose a start date.';
            }
            if (! $isDate($end)) {
                $errors['endDate'] = 'Choose an end date.';
            }
            $range = $isDate($start) && $isDate($end);
            if ($range && $end < $start) {
                $errors['endDate'] = 'End date must be on or after the start date.';
            } elseif ($range && Tz::daysBetween($start, $end) >= self::MAX_DAYS) {
                $errors['endDate'] = 'A single request can cover at most '.self::MAX_DAYS.' days.';
            }
            if ($partial !== null && $partial !== '') {
                if ($start !== $end) {
                    $errors['partialMinutes'] = 'Partial-day leave must be a single day.';
                } elseif (! is_numeric($partial) || (int) $partial < 30 || (int) $partial > 480) {
                    $errors['partialMinutes'] = 'Partial-day minutes must be between 30 and 480.';
                }
            }
            $partial = ($partial === null || $partial === '' || ! is_numeric($partial) || (int) $partial === 0) ? null : (int) $partial;
            if ($type?->requires_document && ! $hasDocument && $submit) {
                $errors['hasDocument'] = "{$type->name} requires a supporting document.";
            }
            if ($range && $end >= $start && ($clash = $this->clash($employee->id, $start, $end))) {
                $errors['startDate'] = $this->clashMessage($clash);
            }
            if ($errors) {
                Api::validation($errors);
            }

            $minutes = $this->workingMinutes($employee, $start, $end, $partial);
            if ($minutes === 0) {
                Api::validation(['startDate' => 'The selected dates contain no scheduled working time (weekends or holidays).']);
            }

            $request = LeaveRequest::query()->create([
                'employee_id' => $employee->id,
                'type_id' => $type->id,
                'start_date' => $start,
                'end_date' => $end,
                'partial_minutes' => $partial,
                'requested_minutes' => $minutes,
                'note' => $note === '' ? null : $note,
                'has_document' => $hasDocument,
                'status' => $submit ? 'PENDING' : 'DRAFT',
            ]);
            if ($submit) {
                $this->notifyManager($employee, $request, $type->name);
            }
            Audit::log($submit ? 'leave.submit' : 'leave.draft', 'LeaveRequest', $request->id, [
                'after' => ['typeId' => $type->id, 'startDate' => $start, 'endDate' => $end, 'requestedMinutes' => $minutes],
            ]);

            return $request->refresh();
        });
    }

    private function clash(string $employeeId, string $start, string $end, ?string $exceptId = null): ?LeaveRequest
    {
        return LeaveRequest::query()->where('employee_id', $employeeId)->whereIn('status', ['PENDING', 'APPROVED'])
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->orderBy('start_date')->first();
    }

    private function clashMessage(LeaveRequest $clash): string
    {
        return 'Overlaps an existing '.strtolower($clash->status)." request ({$clash->start_date->toDateString()} – {$clash->end_date->toDateString()}).";
    }

    private function notifyManager(Employee $employee, LeaveRequest $request, string $typeName): void
    {
        Notifier::employee($employee->manager_id, 'LEAVE_DECISION', 'Leave request to review',
            "{$employee->display_name} requested {$typeName} ".self::span($request).'.', '/leave/approvals');
    }

    private static function span(LeaveRequest $request): string
    {
        $start = $request->start_date->toDateString();
        $end = $request->end_date->toDateString();

        return $start.($end !== $start ? " – {$end}" : '');
    }

    /* ------------------------------------------------------------------ decide */

    public function decide(string $id, string $action, ?string $reason): LeaveRequest
    {
        $reason = $reason !== null ? trim($reason) : null;
        $reason = $reason === '' ? null : $reason;

        return DB::transaction(function () use ($id, $action, $reason) {
            $request = LeaveRequest::query()->find($id);
            if ($request === null || ! $this->visible($request)) {
                Api::notFound('Leave request not found.');
            }
            // The employee row is the lock for everything that changes this employee's leave balance:
            // concurrent decisions queue here and each re-reads the request and the ledger afterwards.
            $employee = Employee::query()->whereKey($request->employee_id)->lockForUpdate()->first();
            $request = LeaveRequest::query()->whereKey($id)->lockForUpdate()->first();

            if (in_array($action, ['NOT_RECOMMENDED', 'REJECT', 'CANCEL'], true) && ($reason === null || mb_strlen($reason) < 3)) {
                Api::validation(['reason' => 'A reason is required.']);
            }

            $me = Ctx::employeeId();
            $by = $me ?? Ctx::userId();
            $own = $me !== null && $request->employee_id === $me;
            $type = LeaveType::query()->find($request->type_id);
            $typeName = $type?->name ?? 'Leave';
            $name = $employee?->display_name ?? 'Unknown';
            $today = Tz::today();
            $recompute = false;

            switch ($action) {
                case 'SUBMIT':
                    if (! $own) {
                        Api::forbidden('Only your own drafts can be submitted.');
                    }
                    if ($request->status !== 'DRAFT') {
                        Api::invalidTransition('Only your own drafts can be submitted.');
                    }
                    if ($type?->requires_document && ! $request->has_document) {
                        Api::validation(['hasDocument' => "{$typeName} requires a supporting document."]);
                    }
                    if ($clash = $this->clash($request->employee_id, $request->start_date->toDateString(), $request->end_date->toDateString(), $request->id)) {
                        Api::invalidTransition($this->clashMessage($clash));
                    }
                    $request->status = 'PENDING';
                    if ($employee !== null) {
                        $this->notifyManager($employee, $request, $typeName);
                    }
                    break;

                case 'RECOMMEND':
                case 'NOT_RECOMMENDED':
                    if (! $this->mayRecommend($request)) {
                        Api::forbidden("You can't review this request.");
                    }
                    if ($request->status !== 'PENDING' || $request->manager_decision !== null) {
                        Api::invalidTransition('This request is no longer awaiting a manager recommendation.');
                    }
                    $request->forceFill(['manager_decision_by' => $by, 'manager_decision' => $action, 'manager_decision_at' => now(), 'manager_decision_reason' => $reason]);
                    Notifier::role('HR', 'LEAVE_DECISION', 'Leave awaiting HR',
                        "{$name}'s {$typeName} was ".($action === 'RECOMMEND' ? 'recommended' : 'not recommended').' by the manager.', '/leave/approvals');
                    break;

                case 'APPROVE':
                    if (! $this->mayDecide($request)) {
                        Api::forbidden('Only HR can approve leave, and never their own.');
                    }
                    if ($request->status !== 'PENDING') {
                        Api::invalidTransition('Only pending requests can be approved.');
                    }
                    if ($type === null) {
                        Api::policyBlocked('The leave type of this request no longer exists.');
                    }
                    $available = $this->available($request->employee_id, $type->id);
                    if (! $type->allow_negative && $available < $request->requested_minutes) {
                        Api::policyBlocked("Insufficient {$type->name} balance: ".self::days($available).' days available, '
                            .self::days($request->requested_minutes)." requested. Negative balances aren't permitted for this type.");
                    }
                    // Reserve future leave, consume current or past leave — one ledger write in this transaction.
                    $future = $request->start_date->toDateString() > $today;
                    LeaveLedgerEntry::query()->create([
                        'employee_id' => $request->employee_id,
                        'type_id' => $type->id,
                        'request_id' => $request->id,
                        'delta_minutes' => -(int) $request->requested_minutes,
                        'entry_type' => $future ? 'RESERVE' : 'USE',
                        'effective_date' => $request->start_date->toDateString(),
                        'policy_version' => PolicyVersion::approved('LEAVE')?->version ?? 1,
                        'created_by' => $by,
                    ]);
                    $request->forceFill(['status' => 'APPROVED', 'hr_decision_by' => $by, 'hr_decision' => 'APPROVED', 'hr_decision_at' => now(), 'hr_decision_reason' => $reason]);
                    Notifier::employee($request->employee_id, 'LEAVE_DECISION', 'Leave approved', "{$typeName} ".self::span($request).' was approved.', '/leave');
                    $recompute = true;
                    break;

                case 'REJECT':
                    if (! $this->mayDecide($request)) {
                        Api::forbidden('Only HR can reject leave.');
                    }
                    if ($request->status !== 'PENDING') {
                        Api::invalidTransition('Only pending requests can be rejected.');
                    }
                    $request->forceFill(['status' => 'REJECTED', 'hr_decision_by' => $by, 'hr_decision' => 'REJECTED', 'hr_decision_at' => now(), 'hr_decision_reason' => $reason]);
                    Notifier::employee($request->employee_id, 'LEAVE_DECISION', 'Leave not approved', (string) $reason, '/leave');
                    break;

                case 'WITHDRAW':
                    if (! $own) {
                        Api::forbidden('Only your own requests can be withdrawn.');
                    }
                    if (! in_array($request->status, ['PENDING', 'DRAFT'], true)) {
                        Api::invalidTransition('Only pending or draft requests can be withdrawn.');
                    }
                    $request->status = 'WITHDRAWN';
                    break;

                case 'CANCEL':
                    if (! $this->mayDecide($request)) {
                        Api::forbidden('Only HR can cancel approved future leave.');
                    }
                    if ($request->status !== 'APPROVED' || $request->start_date->toDateString() <= $today) {
                        Api::invalidTransition('Only HR can cancel approved future leave.');
                    }
                    $this->reverse($request, (string) $reason, $by, $today);
                    $request->forceFill(['status' => 'CANCELLED', 'hr_decision_by' => $by, 'hr_decision' => 'CANCELLED', 'hr_decision_at' => now(), 'hr_decision_reason' => $reason]);
                    Notifier::employee($request->employee_id, 'LEAVE_DECISION', 'Approved leave cancelled', (string) $reason, '/leave');
                    $recompute = true;
                    break;

                default:
                    Api::validation(['action' => 'Unknown action.']);
            }

            $request->save();
            Audit::log('leave.'.strtolower($action), 'LeaveRequest', $request->id, ['reason' => $reason, 'after' => ['status' => $request->status]]);

            // A decision that changes eligibility of days up to today refreshes their daily summaries.
            $from = $request->start_date->toDateString();
            if ($recompute && $from <= $today) {
                Outbox::emit('attendance.recompute', [
                    'employeeId' => $request->employee_id, 'from' => $from, 'to' => min($request->end_date->toDateString(), $today),
                ]);
            }

            return $request;
        });
    }

    /** Append a reversal for every reserve/use entry of the request that has not been reversed yet. */
    private function reverse(LeaveRequest $request, string $reason, ?string $by, string $today): void
    {
        $entries = LeaveLedgerEntry::query()->where('request_id', $request->id)->orderBy('created_at')->orderBy('id')->get();
        $reversed = $entries->where('entry_type', 'REVERSAL')->pluck('reversal_of')->filter()->all();
        foreach ($entries as $entry) {
            if (! in_array($entry->entry_type, ['RESERVE', 'USE'], true) || in_array($entry->id, $reversed, true)) {
                continue;
            }
            LeaveLedgerEntry::query()->create([
                'employee_id' => $request->employee_id,
                'type_id' => $request->type_id,
                'request_id' => $request->id,
                'delta_minutes' => -(int) $entry->delta_minutes,
                'entry_type' => 'REVERSAL',
                'effective_date' => $today,
                'policy_version' => $entry->policy_version,
                'note' => mb_substr("Reversal of {$entry->id}: {$reason}", 0, 250),
                'reversal_of' => $entry->id,
                'created_by' => $by,
            ]);
        }
    }

    /** Minutes as days with one decimal (480-minute day), e.g. 2.5. */
    private static function days(int $minutes): string
    {
        return (string) (round($minutes / 48) / 10);
    }
}
