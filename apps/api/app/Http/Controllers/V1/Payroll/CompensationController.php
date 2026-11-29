<?php

namespace App\Http\Controllers\V1\Payroll;

use App\Http\Controllers\Controller;
use App\Models\CompensationProfile;
use App\Models\Employee;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Tz;
use Illuminate\Http\JsonResponse;

/**
 * Effective-dated compensation profiles (specification section 14). Restricted to compensation.read:
 * administrators and HR do not see salaries without an explicit grant, and every read is audited.
 */
class CompensationController extends Controller
{
    /** GET /compensation */
    public function index(): JsonResponse
    {
        Authz::require('compensation.read');
        Audit::log('compensation.read', 'CompensationProfile', 'list');

        $today = Tz::today();
        $profiles = CompensationProfile::query()->get();
        $employees = Employee::withTrashed()->whereIn('id', $profiles->pluck('employee_id')->unique())->get()->keyBy('id');
        $rows = $profiles->map(function (CompensationProfile $profile) use ($employees, $today) {
            $employee = $employees->get($profile->employee_id);
            $from = $profile->effective_from?->toDateString();
            $to = $profile->effective_to?->toDateString();

            return $profile->toApi() + [
                'employeeName' => $employee?->display_name ?? 'Unknown',
                'employeeCode' => $employee?->employee_code ?? '',
                'current' => $from !== null && $from <= $today && ($to === null || $to >= $today),
            ];
        })->all();
        usort($rows, static fn (array $a, array $b) => [$a['employeeCode'], $b['effectiveFrom']] <=> [$b['employeeCode'], $a['effectiveFrom']]);

        return response()->json($rows);
    }
}
