<?php

namespace App\Domain\Payroll;

use App\Models\CompensationProfile;
use App\Models\DailyAttendance;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Money;
use App\Support\PayrollHash;
use App\Support\Versioning;
use Illuminate\Support\Collection;

/**
 * Derived state of a payroll run: line totals, blocking exceptions, batch totals and the input hash
 * (specification section 14). Everything here is recomputed from stored inputs — it never invents or
 * edits a pay component, so net totals cannot be changed except through proposed and approved lines.
 */
final class RunState
{
    public const MISSING_PROFILE = 'Missing compensation profile';

    public const OVERLAPPING_RATES = 'Overlapping rate periods';

    public const UNSUPPORTED_CURRENCY = 'Unsupported currency';

    public const UNAPPROVED_COMPONENT = 'Unapproved component pending';

    public const PENDING_OVERTIME = 'Overtime awaiting validation';

    public const UNRESOLVED_ATTENDANCE = 'Unresolved attendance';

    public const NEGATIVE_NET = 'Negative net payable';

    /** The portal matches on this prefix to offer "Record exception". */
    public const OWNER_LINE = "Owner's own payroll line requires a recorded exception";

    private const OPEN_OVERTIME = ['PENDING', 'MANAGER_RECOMMENDED', 'FLAGGED'];

    /** 409 unless lines may still change. Locked and paid snapshots are immutable. */
    public static function assertEditable(PayrollRun $run): void
    {
        if ($run->state === 'PAID') {
            Api::invalidTransition('This run is paid. Paid snapshots never change — propose an adjustment in the next period and link it to the original component with correctionOf.');
        }
        if (! $run->isEditable()) {
            Api::invalidTransition('This run is locked. Locked and paid snapshots never change — reopen with an owner reason or add a next-period adjustment.');
        }
    }

    /** Employees whose user currently holds the OWNER role. @return list<string> */
    public static function ownerEmployeeIds(): array
    {
        $userIds = Authz::usersWithRole('OWNER')->pluck('id');

        return $userIds->isEmpty() ? [] : Employee::query()->whereIn('user_id', $userIds)->pluck('id')->all();
    }

    public static function isOwnerEmployee(string $employeeId): bool
    {
        return in_array($employeeId, self::ownerEmployeeIds(), true);
    }

    /**
     * Recompute every line (gross, deductions, net, blocking exceptions) and the run's totals and
     * input hash. Lines are saved; the caller saves the run.
     *
     * @return array{lines:Collection<int,PayrollLine>,exceptions:list<string>,count:int}
     *                                                                                  exceptions are labelled "Employee: reason"
     */
    public static function recompute(PayrollRun $run, ?PayrollPeriod $period = null): array
    {
        $period ??= PayrollPeriod::query()->findOrFail($run->period_id);
        $start = PayrollCalculator::date($period->start_date);
        $end = PayrollCalculator::date($period->end_date);

        $lines = PayrollLine::query()->where('run_id', $run->id)->get();
        $employeeIds = $lines->pluck('employee_id')->all();
        $employees = Employee::withTrashed()->whereIn('id', $employeeIds)->get()->keyBy('id');
        $components = PayComponent::query()->whereIn('line_id', $lines->pluck('id'))->orderBy('created_at')->orderBy('id')->get()->groupBy('line_id');
        $profiles = CompensationProfile::query()->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $end)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start))
            ->get()->groupBy('employee_id');
        $unresolvedDays = [];
        foreach (DailyAttendance::query()->whereIn('employee_id', $employeeIds)->whereDate('business_date', '>=', $start)->whereDate('business_date', '<=', $end)
            ->where(fn ($q) => $q->where('status', 'INCOMPLETE')->orWhere('provisional', true))->get(['employee_id']) as $row) {
            $unresolvedDays[$row->employee_id] = ($unresolvedDays[$row->employee_id] ?? 0) + 1;
        }
        $openOvertime = [];
        foreach (OvertimeRequest::query()->whereIn('employee_id', $employeeIds)->whereDate('date', '>=', $start)->whereDate('date', '<=', $end)
            ->whereIn('status', self::OPEN_OVERTIME)->get(['employee_id']) as $row) {
            $openOvertime[$row->employee_id] = ($openOvertime[$row->employee_id] ?? 0) + 1;
        }
        $owners = self::ownerEmployeeIds();

        $labelled = [];
        $count = 0;
        foreach ($lines as $line) {
            $own = $components[$line->id] ?? collect();
            $totals = Money::line($own->map(fn (PayComponent $c) => ['category' => $c->category, 'amount' => (string) $c->amount, 'status' => $c->status])->all());
            $employee = $employees[$line->employee_id] ?? null;
            $mine = $profiles[$line->employee_id] ?? collect();

            $exceptions = [];
            [$from, $to] = $employee ? PayrollCalculator::employedRange($employee, $period) : [$start, $end];
            if ($line->compensation_profile_id === null || $mine->isEmpty()) {
                $exceptions[] = self::MISSING_PROFILE;
            } elseif (($gap = PayrollCalculator::uncoveredDays($mine, $from, $to)) > 0) {
                $exceptions[] = self::MISSING_PROFILE." for $gap day(s) of the period";
            }
            if (PayrollCalculator::overlapping($mine, $start, $end)) {
                $exceptions[] = self::OVERLAPPING_RATES;
            }
            $foreign = $mine->pluck('currency')->filter(fn ($c) => $c !== $period->currency)->unique()->values();
            if ($foreign->isNotEmpty()) {
                $exceptions[] = self::UNSUPPORTED_CURRENCY.' ('.$foreign->implode(', ').' profile, '.$period->currency.' period)';
            }
            if ($own->contains(fn (PayComponent $c) => $c->status === 'PROPOSED')) {
                $exceptions[] = self::UNAPPROVED_COMPONENT;
            }
            if (($n = $openOvertime[$line->employee_id] ?? 0) > 0) {
                $exceptions[] = self::PENDING_OVERTIME." ($n request(s) in the period)";
            }
            if (($n = $unresolvedDays[$line->employee_id] ?? 0) > 0) {
                $exceptions[] = self::UNRESOLVED_ATTENDANCE." ($n incomplete or provisional day(s))";
            }
            if ($totals['negative']) {
                $exceptions[] = self::NEGATIVE_NET;
            }
            if (in_array($line->employee_id, $owners, true) && ! $run->hasOwnerException($line->employee_id)) {
                $exceptions[] = self::OWNER_LINE;
            }

            $line->forceFill(['gross' => $totals['gross'], 'deductions' => $totals['deductions'], 'net' => $totals['net'], 'exceptions' => $exceptions]);
            if ($line->isDirty()) {
                $line->save();
            }
            $name = $employee?->display_name ?? 'Unknown';
            foreach ($exceptions as $exception) {
                $labelled[] = "$name: $exception";
                $count++;
            }
        }

        $run->totals = PayrollHash::totals($run, $period->currency);
        $run->input_hash = PayrollHash::forRun($run);

        return ['lines' => $lines, 'exceptions' => $labelled, 'count' => $count];
    }

    /**
     * A line changed: recompute, and when the run was under review return it to Draft because the
     * owner would otherwise approve a batch that is no longer the one presented (section 14).
     */
    public static function invalidate(PayrollRun $run, ?PayrollPeriod $period = null, string $reason = 'Line changed while under review'): void
    {
        self::recompute($run, $period);
        if ($run->state === 'UNDER_REVIEW') {
            $run->state = 'DRAFT';
            Audit::log('payroll.run.approval_invalidated', 'PayrollRun', $run->id, ['reason' => $reason, 'after' => ['inputHash' => $run->input_hash]]);
        }
        Versioning::bump($run);
        $run->save();
    }
}
