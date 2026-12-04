<?php

namespace App\Http\Controllers\V1\Identity;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceEvent;
use App\Models\CoverageGap;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\MediaAsset;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\PolicyVersion;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ScoreDispute;
use App\Models\ShiftAssignment;
use App\Models\ShiftTemplate;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TrackingSession;
use App\Models\WorkLog;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Http\JsonResponse;

/**
 * Role-aware dashboard (specification section 4): assigned work, pending reviews, attendance status,
 * unresolved sync issues and approvals relevant to the user. The owner view summarizes workforce
 * delivery and operations — never revenue metrics.
 */
class DashboardController extends Controller
{
    private const OPEN = ['ASSIGNED', 'IN_PROGRESS', 'REVISION_REQUESTED', 'BLOCKED'];

    public function show(): JsonResponse
    {
        $me = Ctx::employeeId();
        $now = now();

        $result = [
            'myTasks' => $this->myTasks($me),
            'pendingReviews' => $this->pendingReviews($me),
            'syncIssues' => $this->syncIssues($me),
            'approvals' => $this->approvals($me),
        ];

        if ($me !== null) {
            $result['attendance'] = $this->attendanceStatus(Ctx::employee());
            $session = TrackingSession::query()->where('employee_id', $me)->where('state', '!=', 'STOPPED')->orderByDesc('started_at')->first();
            $result['tracking'] = array_filter([
                'state' => $session?->state ?? 'NONE',
                'pendingUploads' => (int) ($session?->pending_uploads ?? 0),
                'sessionId' => $session?->id,
            ], static fn ($v) => $v !== null);
        }

        if (Authz::can('dashboard.owner') || Authz::scopeOf('task.read') === 'organization') {
            $today = Tz::today();
            $dayStart = Tz::zonedToUtc($today, '00:00', Ctx::timezone());
            $result['org'] = array_filter([
                'activeProjects' => Project::query()->where('state', 'ACTIVE')->count(),
                'openTasks' => Task::query()->whereIn('state', self::OPEN)->count(),
                'overdueTasks' => Task::query()->whereIn('state', self::OPEN)->where('due_at', '<', $now)->count(),
                'pendingReviews' => Task::query()->where('state', 'SUBMITTED')->count(),
                'presentToday' => AttendanceEvent::query()->where('kind', 'CHECK_IN')->where('occurred_at', '>=', $dayStart)
                    ->where('occurred_at', '<', $dayStart->copy()->addDay())->distinct()->count('employee_id'),
                'activeEmployees' => Employee::query()->where('employment_status', 'ACTIVE')->count(),
                'onLeaveToday' => LeaveRequest::query()->where('status', 'APPROVED')->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->count(),
                'trackingNow' => TrackingSession::query()->whereIn('state', ['ACTIVE', 'IDLE'])->count(),
                'payrollState' => Authz::can('payroll.read')
                    ? PayrollRun::query()->where('state', '!=', 'PAID')->whereNull('superseded_at')->orderByDesc('created_at')->value('state')
                    : null,
                'outputAcceptedPoints' => (float) Task::query()->whereIn('state', ['APPROVED', 'COMPLETED'])->sum('baseline_points'),
            ], static fn ($v) => $v !== null);
        }

        if (Authz::can('dashboard.manager') || Authz::can('dashboard.owner')) {
            $result['team'] = ['workload' => $this->workload($me)];
        }

        return response()->json($result);
    }

    private function myTasks(?string $me): array
    {
        if ($me === null) {
            return ['open' => 0, 'dueSoon' => 0, 'overdue' => 0, 'revision' => 0, 'items' => []];
        }
        $now = now();
        $mine = Task::query()->where('assignee_id', $me)->whereIn('state', [...self::OPEN, 'SUBMITTED'])->orderByDue()->orderBy('id')->get();

        return [
            'open' => $mine->count(),
            'dueSoon' => $mine->filter(fn (Task $t) => $t->due_at !== null && $t->due_at >= $now && $t->due_at < $now->copy()->addDays(3))->count(),
            'overdue' => $mine->filter(fn (Task $t) => $t->isOverdueAt($now) && $t->state !== 'SUBMITTED')->count(),
            'revision' => $mine->where('state', 'REVISION_REQUESTED')->count(),
            'items' => Api::list($mine->take(6)),
        ];
    }

    private function pendingReviews(?string $me): array
    {
        if ($me === null) {
            return ['count' => 0, 'items' => []];
        }
        $tasks = Task::query()->where('state', 'SUBMITTED')->where('reviewer_id', $me)->orderByDue()->get();
        $items = [];
        foreach ($tasks as $task) {
            $submission = Submission::query()->where('task_id', $task->id)->where('state', 'SUBMITTED')->orderByDesc('sequence')->first();
            $items[] = array_filter(['task' => $task->toApi(), 'submission' => $submission?->toApi()]);
        }

        return ['count' => count($items), 'items' => $items];
    }

    /** Pending uploads and recent coverage gaps. Gaps are unknown coverage, never idle or worked time. */
    private function syncIssues(?string $me): array
    {
        $items = [];
        if ($me !== null) {
            $drafts = Submission::query()->where('author_id', $me)->where('state', 'DRAFT')->get();
            foreach ($drafts as $draft) {
                $mediaIds = SubmissionFile::query()->where('submission_id', $draft->id)->pluck('media_id');
                $pending = MediaAsset::query()->whereIn('id', $mediaIds)->where('state', '!=', 'AVAILABLE')->count();
                if ($pending > 0) {
                    $title = Task::query()->whereKey($draft->task_id)->value('title');
                    $items[] = ['label' => "$pending upload(s) still processing for \"$title\"", 'href' => "/tasks/{$draft->task_id}"];
                }
            }
            $sessionIds = TrackingSession::query()->where('employee_id', $me)->where('started_at', '>=', now()->subDays(7))->pluck('id');
            foreach (CoverageGap::query()->whereIn('session_id', $sessionIds)->orderByDesc('start_at')->limit(5)->get() as $gap) {
                $items[] = [
                    'label' => sprintf('Unknown coverage %s–%s UTC (%s)', $gap->start_at->utc()->format('H:i'), $gap->end_at->utc()->format('H:i'), strtolower(str_replace('_', ' ', $gap->reason))),
                    'href' => '/tracking',
                ];
            }
        }

        return ['count' => count($items), 'items' => $items];
    }

    /** @return list<array{label:string,count:int,href:string}> */
    private function approvals(?string $me): array
    {
        $out = [];
        $scope = Authz::visibleEmployees('attendance.read');
        $inScope = fn ($query) => $scope === 'all' ? $query : $query->whereIn('employee_id', $scope);
        $notMine = fn ($query) => $me === null ? $query : $query->where('employee_id', '!=', $me);
        $add = function (string $label, int $count, string $href) use (&$out): void {
            if ($count > 0) {
                $out[] = compact('label', 'count', 'href');
            }
        };

        if (Authz::can('attendance.recommend')) {
            $add('Attendance corrections to validate', $inScope($notMine(AttendanceCorrection::query()->where('status', 'PROPOSED')))->count(), '/attendance/approvals');
        }
        if (Authz::can('attendance.approve')) {
            $add('Attendance corrections awaiting HR', $notMine(AttendanceCorrection::query()->where('status', 'MANAGER_VALIDATED'))->count(), '/attendance/approvals');
        }
        if (Authz::can('leave.recommend')) {
            $add('Leave requests to recommend', $inScope($notMine(LeaveRequest::query()->where('status', 'PENDING')->whereNull('manager_decision')))->count(), '/leave/approvals');
        }
        if (Authz::can('leave.approve')) {
            $add('Leave requests awaiting HR', $notMine(LeaveRequest::query()->where('status', 'PENDING'))->count(), '/leave/approvals');
        }
        if (Authz::can('overtime.recommend')) {
            $add('Overtime to review', $inScope(OvertimeRequest::query()->whereIn('status', ['PENDING', 'FLAGGED']))->count(), '/overtime');
        }
        if (Authz::can('overtime.validate')) {
            $add('Overtime awaiting payroll validation', OvertimeRequest::query()->where('status', 'MANAGER_RECOMMENDED')->count(), '/overtime');
        }
        if (Authz::can('payroll.approve')) {
            $add('Payroll runs awaiting owner approval', PayrollRun::query()->where('state', 'UNDER_REVIEW')->whereNull('superseded_at')->count(), '/payroll');
        }
        if (Authz::can('policy.approve')) {
            $add('Policies awaiting approval', PolicyVersion::query()->where('status', 'PENDING_APPROVAL')->count(), '/admin?tab=policies');
        }
        if (Authz::can('score.dispute.resolve')) {
            $add('Score disputes to resolve', ScoreDispute::query()->whereIn('status', ['OPEN', 'UNDER_REVIEW'])->count(), '/scores');
        }
        if (Authz::can('worklog.review')) {
            $add('Work logs to review', $inScope($notMine(WorkLog::query()->where('status', 'SUBMITTED')))->count(), '/worklogs');
        }

        return $out;
    }

    private function attendanceStatus(Employee $employee): array
    {
        $tz = Ctx::timezone();
        $dayStart = Tz::zonedToUtc(Tz::today($tz), '00:00', $tz);
        $last = AttendanceEvent::query()->where('employee_id', $employee->id)
            ->where('occurred_at', '>=', $dayStart)->where('occurred_at', '<', $dayStart->copy()->addDay())
            ->orderByDesc('occurred_at')->orderByDesc('id')->first();

        $shift = $this->shiftFor($employee);
        $label = $shift ? "{$shift->name} {$shift->local_start}–{$shift->local_end}" : null;
        if ($last === null) {
            return array_filter(['status' => 'NOT_CHECKED_IN', 'shift' => $label]);
        }
        $status = ['CHECK_IN' => 'WORKING', 'BREAK_END' => 'WORKING', 'BREAK_START' => 'ON_BREAK', 'CHECK_OUT' => 'CHECKED_OUT'][$last->kind] ?? 'WORKING';

        return array_filter(['status' => $status, 'since' => Api::ts($last->occurred_at), 'shift' => $label]);
    }

    private function shiftFor(Employee $employee): ?ShiftTemplate
    {
        $today = now()->toDateString();
        $assignment = ShiftAssignment::query()
            ->where(fn ($q) => $q->where('employee_id', $employee->id)->when($employee->team_id, fn ($q2) => $q2->orWhere('team_id', $employee->team_id)))
            ->whereDate('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderByRaw('CASE WHEN employee_id IS NULL THEN 1 ELSE 0 END')->first();

        return $assignment ? ShiftTemplate::query()->find($assignment->shift_template_id) : null;
    }

    /** Open work per employee the caller manages (or everyone on a project, for organization scope). */
    private function workload(?string $me): array
    {
        $visible = Authz::visibleEmployees('task.read');
        $employees = Employee::query()->where('employment_status', 'ACTIVE')->orderBy('employee_code');
        if ($visible === 'all') {
            $onProjects = ProjectMember::query()->pluck('employee_id')->merge(Task::query()->whereNotNull('assignee_id')->pluck('assignee_id'))->unique();
            $employees->whereIn('id', $onProjects);
        } else {
            $employees->whereIn('id', array_values(array_diff($visible, [$me])));
        }

        $now = now();
        $rows = [];
        foreach ($employees->get() as $employee) {
            $tasks = Task::query()->where('assignee_id', $employee->id)->whereIn('state', [...self::OPEN, 'SUBMITTED'])->get();
            $rows[] = [
                'employee' => $employee->toApi(),
                'open' => $tasks->count(),
                'points' => (float) $tasks->sum(fn (Task $t) => (float) $t->baseline_points),
                'overdue' => $tasks->filter(fn (Task $t) => $t->isOverdueAt($now) && $t->state !== 'SUBMITTED')->count(),
                'blocked' => $tasks->where('state', 'BLOCKED')->count(),
            ];
        }

        return $rows;
    }
}
