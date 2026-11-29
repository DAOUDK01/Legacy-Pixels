<?php

namespace App\Http\Controllers\V1\Payroll;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollApproval;
use App\Models\Payslip;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Payslips are immutable snapshots published when the owner approves a run. Employees see only their
 * own (a colleague's id is 404, AC01); payroll staff may open any payslip and that read is audited.
 * Responses are never cacheable (RequestContext sends `Cache-Control: no-store, private`).
 */
class PayslipController extends Controller
{
    /** GET /me/payslips */
    public function mine(): JsonResponse
    {
        Authz::require('payslip.read');
        $employeeId = Ctx::employeeId();
        $items = $employeeId === null ? [] : Api::list(
            Payslip::query()->where('employee_id', $employeeId)->whereNull('withdrawn_at')->orderByDesc('published_at')->orderByDesc('id')->get(),
        );

        return response()->json(['items' => $items]);
    }

    /** GET /payslips/{id} */
    public function show(string $id): JsonResponse
    {
        $payslip = Str::isUuid($id) ? Payslip::query()->whereNull('withdrawn_at')->find($id) : null;
        $own = $payslip !== null && $payslip->employee_id === Ctx::employeeId();
        if ($payslip === null || (! $own && ! Authz::can('payroll.read'))) {
            Api::notFound('Payslip not found.');
        }
        if (! $own) {
            Audit::log('payslip.read', 'Payslip', $payslip->id);
        }
        $approval = PayrollApproval::query()->where('run_id', $payslip->run_id)->whereKey($payslip->approval_id)->first();
        $employee = Employee::withTrashed()->find($payslip->employee_id);

        return response()->json(array_filter([
            'payslip' => $payslip->toApi(),
            'approval' => $approval?->toSummary(),
            'employee' => $employee ? ['displayName' => $employee->display_name, 'employeeCode' => $employee->employee_code, 'title' => $employee->title] : null,
            'organization' => Ctx::org()?->name ?? '',
        ], static fn ($v) => $v !== null));
    }
}
