<?php

namespace App\Domain\People;

use App\Models\Asset;
use App\Models\AttendanceCorrection;
use App\Models\Device;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Task;
use App\Models\User;

/**
 * Offboarding checklist (specification section 15 and the runbook in section 29), computed live from
 * the database on every request: task reassignment, pending reviews, attendance finalization, final
 * payroll review, asset return, access revocation, direct Drive access and retention.
 */
final class OffboardingChecklist
{
    private const OPEN_TASK_STATES = ['DRAFT', 'ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'REVISION_REQUESTED', 'BLOCKED'];

    public static function for(Employee $employee): array
    {
        $tasks = Task::query()->where('assignee_id', $employee->id)->whereIn('state', self::OPEN_TASK_STATES)->orderBy('due_at')->pluck('title');
        $reviews = Task::query()->where('reviewer_id', $employee->id)->where('state', 'SUBMITTED')->count();
        $corrections = AttendanceCorrection::query()->where('employee_id', $employee->id)->whereIn('status', ['PROPOSED', 'MANAGER_VALIDATED'])->count();
        $leaves = LeaveRequest::query()->where('employee_id', $employee->id)->whereIn('status', ['PENDING', 'DRAFT'])->count();

        $openRuns = PayrollRun::query()->whereNotIn('state', ['PAID', 'EXPORTED'])->whereNull('superseded_at')->pluck('id');
        $inRun = $openRuns->isNotEmpty() && PayrollLine::query()->whereIn('run_id', $openRuns)->where('employee_id', $employee->id)->exists();

        $assets = Asset::query()->where('assigned_employee_id', $employee->id)->whereIn('state', ['ASSIGNED', 'RETURN_REQUESTED'])->orderBy('asset_tag')->get();
        $devices = Device::query()->where('employee_id', $employee->id)->where('status', '!=', 'REVOKED')->count();
        $user = $employee->user_id !== null ? User::query()->find($employee->user_id) : null;
        $sessions = StatusChanges::liveSessionCount($user?->id);
        $accessOpen = $devices > 0 || $sessions > 0 || $user?->status === 'ACTIVE';

        $items = [
            self::item('tasks', 'Reassign open tasks', $tasks->isNotEmpty() ? 'PENDING' : 'DONE',
                $tasks->isNotEmpty() ? $tasks->count().' open task(s): '.$tasks->implode(', ') : 'No open assignments.', '/tasks'),
            self::item('reviews', 'Reassign pending reviews', $reviews ? 'PENDING' : 'DONE',
                $reviews ? "$reviews submission(s) waiting for this reviewer." : 'No pending reviews.', '/reviews'),
            self::item('attendance', 'Finalize attendance & leave', $corrections || $leaves ? 'PENDING' : 'DONE',
                "$corrections open correction(s), $leaves pending leave request(s).", '/attendance/approvals'),
            self::item('payroll', 'Final payroll review', $inRun ? 'PENDING' : 'N/A',
                $inRun ? 'Included in an unapproved payroll run — review the final line with payroll.' : 'Not in an open payroll run.', '/payroll'),
            self::item('assets', 'Recover assets', $assets->isNotEmpty() ? 'PENDING' : 'DONE',
                $assets->isNotEmpty() ? $assets->map(fn (Asset $a) => "{$a->asset_tag} ({$a->model})")->implode(', ') : 'No assets in custody.', '/assets'),
            self::item('access', 'Revoke portal sessions & device keys', $accessOpen ? 'PENDING' : 'DONE',
                "$devices active device credential(s); $sessions live portal session(s); portal account ".($user !== null ? strtolower($user->status) : 'none').'.'),
            self::item('drive', 'Remove & verify direct Drive access', 'N/A',
                'Employees have portal-only media access by default; verify no native Shared Drive membership exists.'),
            self::item('retention', 'Apply retention schedule', $employee->employment_status === 'OFFBOARDED' ? 'PENDING' : 'N/A',
                'Historical submissions, approvals and payroll are preserved; personal data follows the approved retention workflow.'),
        ];

        return [
            'employeeId' => $employee->id,
            'employmentStatus' => $employee->employment_status,
            'items' => $items,
        ];
    }

    private static function item(string $key, string $label, string $status, string $detail, ?string $href = null): array
    {
        $item = ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail];
        if ($href !== null) {
            $item['href'] = $href;
        }

        return $item;
    }
}
