<?php

namespace App\Domain\Payroll;

use App\Models\CompensationProfile;
use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;

/** JSON shapes of the payroll screens (same contract as the portal's RunDetail / LineDetail types). */
final class RunPresenter
{
    /** Employee id of the caller, or the user id for accounts without an employee record. */
    public static function actorId(): string
    {
        return Ctx::employeeId() ?? (string) Ctx::userId();
    }

    public static function isPreparer(PayrollRun $run): bool
    {
        return in_array($run->prepared_by, array_filter([Ctx::employeeId(), Ctx::userId()]), true);
    }

    /** Run, period, register lines, exception count and what the caller may do next. */
    public static function detail(PayrollRun $run): array
    {
        $period = PayrollPeriod::query()->findOrFail($run->period_id);
        $lines = PayrollLine::query()->where('run_id', $run->id)->get();
        $employees = Employee::withTrashed()->whereIn('id', $lines->pluck('employee_id'))->get()->keyBy('id');
        $profiles = CompensationProfile::query()->whereIn('id', $lines->pluck('compensation_profile_id')->filter())->get()->keyBy('id');

        $rows = $lines->map(function (PayrollLine $line) use ($employees, $profiles) {
            $employee = $employees[$line->employee_id] ?? null;
            $row = $line->toApi();
            if ($basis = ($profiles[$line->compensation_profile_id] ?? null)?->basis) {
                $row['basis'] = $basis;
            }
            $row['employeeName'] = $employee?->display_name ?? 'Unknown';
            $row['employeeCode'] = $employee?->employee_code ?? '';

            return $row;
        })->sortBy('employeeCode', SORT_STRING)->values()->all();

        $session = Ctx::get()->session;
        $detail = [
            'run' => $run->toApi(),
            'period' => $period->toApi(),
            'lines' => $rows,
            'exceptionCount' => array_sum(array_map(static fn (array $row) => count($row['exceptions']), $rows)),
            'permissions' => [
                'canPrepare' => Authz::can('payroll.prepare'),
                'canApprove' => Authz::can('payroll.approve') && ! self::isPreparer($run),
                'canExport' => Authz::can('payroll.export'),
                'canReopen' => Authz::can('payroll.reopen'),
                'canDecideComponents' => Authz::can('payroll.approve') || Authz::can('overtime.validate'),
                'isPreparer' => self::isPreparer($run),
            ],
        ];
        if ($session?->auth_time !== null) {
            $detail['reauthValidUntil'] = Api::ts($session->auth_time->copy()->addMinutes((int) config('portal.session.reauth_minutes', 10)));
        }

        return $detail;
    }

    /** One line with its run, wage profile and employee header. */
    public static function line(PayrollLine $line, PayrollRun $run): array
    {
        $employee = Employee::withTrashed()->find($line->employee_id);
        $profile = $line->compensation_profile_id ? CompensationProfile::query()->find($line->compensation_profile_id) : null;

        return array_filter([
            'line' => $line->toApi(),
            'run' => $run->toApi(),
            'profile' => $profile?->toApi(),
            'employee' => $employee ? [
                'id' => $employee->id,
                'displayName' => $employee->display_name,
                'employeeCode' => $employee->employee_code,
                'title' => $employee->title,
            ] : null,
        ], static fn ($v) => $v !== null);
    }
}
