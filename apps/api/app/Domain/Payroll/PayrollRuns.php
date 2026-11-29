<?php

namespace App\Domain\Payroll;

use App\Models\Employee;
use App\Models\PayComponent;
use App\Models\PayrollApproval;
use App\Models\PayrollExport;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Versioning;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Payroll run workflow (specification section 14):
 * Open period -> Draft -> Under review -> Owner approved and Locked -> Exported -> Marked paid.
 * Owner approval itself lives in ApprovalService. Nothing here initiates a payment.
 */
final class PayrollRuns
{
    private const ZERO_TOTALS = ['gross' => '0.00', 'deductions' => '0.00', 'net' => '0.00', 'employees' => 0];

    public function __construct(private readonly DraftBuilder $builder) {}

    /** A run the caller may read (payroll.read) or 404. Lock it when it is about to be transitioned. */
    public static function visible(string $id, bool $lock = false): PayrollRun
    {
        Authz::require('payroll.read');
        $query = PayrollRun::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return (Str::isUuid($id) ? $query->find($id) : null) ?? Api::notFound('Payroll run not found.');
    }

    /** Draft generation for an open period (payroll.prepare). */
    public function create(?string $periodId): PayrollRun
    {
        return DB::transaction(function () use ($periodId): PayrollRun {
            $period = $periodId !== null && Str::isUuid($periodId) ? PayrollPeriod::query()->lockForUpdate()->find($periodId) : null;
            if ($period === null) {
                Api::validation(['periodId' => 'Choose a payroll period.']);
            }
            if ($period->state !== 'OPEN') {
                Api::invalidTransition('This period is closed. Use a next-period adjustment instead.');
            }
            $active = PayrollRun::query()->where('period_id', $period->id)->whereNull('superseded_at')->orderByDesc('revision')->first();
            if ($active !== null) {
                Api::invalidTransition('A '.str_replace('_', ' ', strtolower($active->state))." run already exists for {$period->label}.");
            }

            $run = PayrollRun::query()->create([
                'period_id' => $period->id,
                'revision' => (int) PayrollRun::query()->where('period_id', $period->id)->max('revision') + 1,
                'state' => 'DRAFT',
                'prepared_by' => RunPresenter::actorId(),
                'input_hash' => 'pending',
                'totals' => self::ZERO_TOTALS + ['currency' => $period->currency],
                'version' => 1,
            ]);
            $lines = $this->builder->build($run, $period, $run->prepared_by);
            $state = RunState::recompute($run, $period);
            $run->save();
            Audit::log('payroll.run.create', 'PayrollRun', $run->id, [
                'after' => ['period' => $period->label, 'revision' => $run->revision, 'employees' => $lines, 'exceptions' => $state['count'], 'inputHash' => $run->input_hash],
            ]);

            return $run;
        });
    }

    /** Draft -> Under review. Exceptions are recomputed so the owner sees the current blocking queue. */
    public function submitForReview(Request $request, string $id): PayrollRun
    {
        Authz::require('payroll.prepare');

        return DB::transaction(function () use ($request, $id): PayrollRun {
            $run = self::visible($id, true);
            Versioning::check($request, $run);
            if ($run->state !== 'DRAFT') {
                Api::invalidTransition('Only a draft run can be submitted for review.');
            }
            $state = RunState::recompute($run);
            $run->state = 'UNDER_REVIEW';
            Versioning::bump($run);
            $run->save();

            Audit::log('payroll.run.submit_review', 'PayrollRun', $run->id, ['after' => ['inputHash' => $run->input_hash, 'exceptions' => $state['count']]]);
            Notifier::role('OWNER', 'PAYROLL_PUBLISHED', 'Payroll ready for owner review', "Revision {$run->revision} submitted with {$state['count']} open exception(s).", "/payroll/runs/{$run->id}");
            // HR has no payroll access: the notice points at the attendance exceptions they validate.
            Notifier::role('HR', 'PAYROLL_PUBLISHED', 'Validate payroll attendance exceptions', 'A payroll run is under review. Resolve incomplete or provisional attendance for the period.', '/attendance');

            return $run;
        });
    }

    /**
     * Explicit recorded exception for the owner's own payroll line (section 3). The reason is the
     * retained evidence of the review; it is audited and kept on the run.
     */
    public function recordOwnerException(Request $request, string $id, string $employeeId, string $reason): PayrollRun
    {
        return DB::transaction(function () use ($request, $id, $employeeId, $reason): PayrollRun {
            $run = self::visible($id, true);
            RunState::assertEditable($run);
            Versioning::check($request, $run);
            if (! Str::isUuid($employeeId) || ! RunState::isOwnerEmployee($employeeId)) {
                Api::validation(['employeeId' => "Owner exceptions apply only to the owner's own line."]);
            }
            if (! PayrollLine::query()->where('run_id', $run->id)->where('employee_id', $employeeId)->exists()) {
                Api::validation(['employeeId' => 'This run has no payroll line for that employee.']);
            }
            if (mb_strlen($reason) < 10) {
                Api::validation(['reason' => "Record why the owner's own line is approved and what review evidence exists."]);
            }

            $exceptions = array_values(array_filter($run->owner_exceptions ?? [], static fn ($e) => ($e['employeeId'] ?? null) !== $employeeId));
            $exceptions[] = ['employeeId' => $employeeId, 'reason' => $reason, 'by' => RunPresenter::actorId(), 'at' => Api::ts(now())];
            $run->owner_exceptions = $exceptions;
            RunState::recompute($run);
            Versioning::bump($run);
            $run->save();
            Audit::log('payroll.owner_exception.record', 'PayrollRun', $run->id, ['reason' => $reason, 'after' => ['employeeId' => $employeeId]]);

            return $run;
        });
    }

    /**
     * Formula-injection-safe CSV register of a locked run. The export is identified with the exporter
     * (watermark row + export id), recorded in payroll_exports with an expiry and audited.
     *
     * @return array{export:array,filename:string,csv:string}
     */
    public function export(string $id): array
    {
        Authz::require('payroll.export');

        return DB::transaction(function () use ($id): array {
            $run = self::visible($id, true);
            if (! in_array($run->state, PayrollRun::LOCKED_STATES, true)) {
                Api::invalidTransition('Only owner-approved, locked runs can be exported.');
            }
            if ($run->isSuperseded()) {
                Api::invalidTransition('This revision was reopened and superseded. Export the current revision instead.');
            }
            $period = PayrollPeriod::query()->findOrFail($run->period_id);
            $ctx = Ctx::get();
            $at = now();
            $who = $ctx->employee?->display_name ?? $ctx->user?->email ?? 'Unknown';
            $exportId = (string) Str::uuid7();
            $watermark = sprintf(
                '# CONFIDENTIAL payroll register — %s rev %d — exported by %s at %s (%s) — export %s',
                $period->label, $run->revision, $who, $at->copy()->setTimezone($period->timezone)->format('d M Y H:i'), $period->timezone, $exportId,
            );
            $export = PayrollExport::query()->create([
                'id' => $exportId,
                'run_id' => $run->id,
                'exported_by' => RunPresenter::actorId(),
                'format' => 'CSV',
                'watermark' => $watermark,
                'exported_at' => $at,
                'expires_at' => $at->copy()->addHours((int) config('portal.exports.ttl_hours', 24)),
            ]);

            // A paid run is an immutable snapshot: the access is logged, the run row is left untouched.
            if ($run->state !== 'PAID') {
                if ($run->state === 'LOCKED') {
                    $run->state = 'EXPORTED';
                }
                $run->exported_at ??= $at;
                Versioning::bump($run);
                $run->save();
            }

            $approval = PayrollApproval::query()->where('run_id', $run->id)->first();
            $lines = PayrollLine::query()->where('run_id', $run->id)->get();
            $employees = Employee::withTrashed()->whereIn('id', $lines->pluck('employee_id'))->get()->keyBy('id');
            $currency = $run->totals['currency'] ?? $period->currency;
            $rows = [[$watermark], ['employee_code', 'employee', 'gross', 'deductions', 'net', 'currency', 'approval_id', 'input_hash']];
            foreach ($lines->sortBy(fn (PayrollLine $l) => $employees[$l->employee_id]?->employee_code ?? '') as $line) {
                $employee = $employees[$line->employee_id] ?? null;
                $rows[] = [$employee?->employee_code, $employee?->display_name, $line->gross, $line->deductions, $line->net, $currency, $approval?->id, $run->input_hash];
            }
            $rows[] = ['TOTAL', '', $run->totals['gross'] ?? '0.00', $run->totals['deductions'] ?? '0.00', $run->totals['net'] ?? '0.00', $currency, '', ''];

            Audit::log('payroll.export', 'PayrollRun', $run->id, [
                'after' => ['exportId' => $export->id, 'format' => 'CSV', 'lines' => $lines->count(), 'expiresAt' => Api::ts($export->expires_at)],
            ]);

            return [
                'export' => $export->toSummary(),
                'filename' => 'payroll-'.substr(PayrollCalculator::date($period->start_date), 0, 7).'-rev'.$run->revision.'.csv',
                'csv' => RegisterCsv::render($rows),
            ];
        });
    }

    /** Exported -> Paid: records the external payment reference and date. No payment is initiated. */
    public function markPaid(Request $request, string $id, string $reference, string $paidDate): PayrollRun
    {
        return DB::transaction(function () use ($request, $id, $reference, $paidDate): PayrollRun {
            $run = self::visible($id, true);
            Versioning::check($request, $run);
            if ($run->state !== 'EXPORTED') {
                Api::invalidTransition($run->state === 'PAID' ? 'This run is already marked paid.' : 'Export the locked run before marking it paid.');
            }
            if ($run->isSuperseded()) {
                Api::invalidTransition('This revision was reopened and superseded. Only the current revision can be marked paid.');
            }
            $errors = [];
            if (mb_strlen($reference) < 3) {
                $errors['paymentReference'] = 'Enter the external payment reference.';
            } elseif (mb_strlen($reference) > 200) {
                $errors['paymentReference'] = 'Keep the reference under 200 characters.';
            }
            $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $paidDate, $m) === 1 ? [(int) $m[2], (int) $m[3], (int) $m[1]] : null;
            if ($parts === null || ! checkdate(...$parts)) {
                $errors['paidDate'] = 'Enter the payment date.';
            }
            if ($errors) {
                Api::validation($errors);
            }

            $run->state = 'PAID';
            $run->payment_reference = $reference;
            $run->paid_at = Carbon::parse($paidDate.'T12:00:00Z');
            Versioning::bump($run);
            $run->save();
            Audit::log('payroll.mark_paid', 'PayrollRun', $run->id, ['after' => ['paymentReference' => $reference, 'paidDate' => $paidDate]]);

            return $run;
        });
    }

    /**
     * Owner-controlled reopen of a locked or exported run: the approved revision is preserved and
     * superseded, a new draft revision is created from it and its unpaid payslips are withdrawn.
     * A paid run can never be reopened — corrections become next-period adjustments.
     */
    public function reopen(Request $request, string $id, string $reason): PayrollRun
    {
        Authz::require('payroll.reopen');

        return DB::transaction(function () use ($request, $id, $reason): PayrollRun {
            $run = self::visible($id, true);
            Versioning::check($request, $run);
            if ($run->state === 'PAID') {
                Api::invalidTransition('Paid snapshots never change. Propose an adjustment in the next period and link it to the original component with correctionOf instead.');
            }
            if (! in_array($run->state, ['LOCKED', 'EXPORTED'], true)) {
                Api::invalidTransition('Only locked or exported runs can be reopened.');
            }
            if ($run->isSuperseded()) {
                Api::invalidTransition('This revision was already reopened.');
            }
            if (mb_strlen($reason) < 10) {
                Api::validation(['reason' => 'Explain why the approved run must be reopened.']);
            }

            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($run->period_id);
            $next = PayrollRun::query()->create([
                'period_id' => $run->period_id,
                'revision' => (int) PayrollRun::query()->where('period_id', $run->period_id)->max('revision') + 1,
                'state' => 'DRAFT',
                'prepared_by' => $run->prepared_by,
                'input_hash' => 'pending',
                'totals' => self::ZERO_TOTALS + ['currency' => $period->currency],
                'owner_exceptions' => [],
                'reopened_from_id' => $run->id,
                'reopen_reason' => $reason,
                'version' => 1,
            ]);
            foreach (PayrollLine::query()->where('run_id', $run->id)->get() as $line) {
                $copy = PayrollLine::query()->create([
                    'run_id' => $next->id,
                    'employee_id' => $line->employee_id,
                    'compensation_profile_id' => $line->compensation_profile_id,
                    'wage_snapshot' => $line->wage_snapshot,
                    'attendance_snapshot' => $line->attendance_snapshot,
                    'scheduled_minutes' => $line->scheduled_minutes,
                    'payable_minutes' => $line->payable_minutes,
                    'gross' => $line->gross,
                    'deductions' => $line->deductions,
                    'net' => $line->net,
                    'exceptions' => [],
                ]);
                foreach (PayComponent::query()->where('line_id', $line->id)->orderBy('created_at')->orderBy('id')->get() as $component) {
                    PayComponent::query()->create([
                        'line_id' => $copy->id,
                        'category' => $component->category,
                        'description' => $component->description,
                        'quantity' => $component->quantity,
                        'unit_rate' => $component->getRawOriginal('unit_rate'),
                        'amount' => $component->getRawOriginal('amount'),
                        'status' => $component->status,
                        'proposed_by' => $component->proposed_by,
                        'approved_by' => $component->approved_by,
                        'evidence' => $component->evidence,
                        'correction_of' => $component->correction_of,
                        'ot_rate_basis' => $component->ot_rate_basis,
                        'decision_reason' => $component->decision_reason,
                        'created_at' => $component->created_at,
                    ]);
                }
            }

            $run->superseded_at = now();
            Versioning::bump($run);
            $run->save();
            $period->state = 'OPEN';
            $period->save();
            $withdrawn = Payslip::query()->where('run_id', $run->id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);

            RunState::recompute($next, $period);
            $next->save();
            Audit::log('payroll.run.reopen', 'PayrollRun', $run->id, [
                'reason' => $reason,
                'after' => ['newRevision' => $next->revision, 'newRunId' => $next->id, 'payslipsWithdrawn' => $withdrawn],
            ]);
            Notifier::role('PAYROLL', 'PAYROLL_PUBLISHED', 'Payroll reopened', "Revision {$next->revision} created: $reason", "/payroll/runs/{$next->id}");

            return $next;
        });
    }
}
