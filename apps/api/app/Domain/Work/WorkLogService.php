<?php

namespace App\Domain\Work;

use App\Models\DailyAttendance;
use App\Models\Employee;
use App\Models\Task;
use App\Models\WorkLog;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Support\Collection;

/**
 * Work logs (specification sections 12 and 21): a log names the task, business date, duration and
 * description. Explicit intervals may not overlap; the daily total is capped against the available
 * attendance plus approved non-tracked work; nobody reviews their own logs.
 * Call the mutating methods inside a database transaction.
 */
final class WorkLogService
{
    public const SOURCES = ['MANUAL', 'AGENT_LINKED', 'MEETING', 'OFFLINE_WORK'];

    /** Work the attendance record cannot account for; it counts only once a reviewer approved it. */
    public const NON_TRACKED = ['MEETING', 'OFFLINE_WORK'];

    /** Absolute ceiling per business date (minutes). */
    public const DAILY_CAP = 720;

    /** @return list<array<string,mixed>> */
    public static function forTask(string $taskId): array
    {
        $task = WorkAccess::task($taskId);
        $me = Ctx::employeeId();
        $manager = WorkAccess::canManageTask($task);

        return Api::list(WorkLog::query()->where('task_id', $task->id)
            ->when(! $manager, fn ($q) => $me === null ? $q->whereRaw('1 = 0') : $q->where('employee_id', $me))
            ->orderByDesc('business_date')->orderByDesc('created_at')->get());
    }

    /** @param  array<string,mixed>  $data  validated body: businessDate, durationMinutes, description, source, startAt, endAt */
    public static function create(string $taskId, array $data): WorkLog
    {
        $task = WorkAccess::task($taskId);
        if (! WorkAccess::permissions($task)['canLogWork']) {
            Api::forbidden('Only the assignee can log work on this task.');
        }
        $me = Ctx::employeeId();
        // Serialize this employee's entries so the overlap and daily-cap checks cannot race.
        Employee::query()->lockForUpdate()->find($me);

        $errors = [];
        $source = $data['source'] ?? 'MANUAL';
        if (! in_array($source, self::SOURCES, true)) {
            $errors['source'] = 'Choose a valid source.';
        }
        $date = is_string($data['businessDate'] ?? null) ? $data['businessDate'] : '';
        $minutes = self::int($data['durationMinutes'] ?? null);

        // Optional explicit interval (start/end); duration-only logs are reconciled by the daily total.
        $start = $end = null;
        if (($data['startAt'] ?? null) !== null || ($data['endAt'] ?? null) !== null) {
            $start = TaskService::instant($data['startAt'] ?? null);
            $end = TaskService::instant($data['endAt'] ?? null);
            if ($start === null) {
                $errors['startAt'] = 'Give the start of the interval.';
            }
            if ($end === null) {
                $errors['endAt'] = 'Give the end of the interval.';
            }
            if ($start !== null && $end !== null) {
                $span = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
                if ($span <= 0) {
                    $errors['endAt'] = 'The interval must end after it starts.';
                } elseif ($end->greaterThan(now())) {
                    $errors['endAt'] = "Work can't be logged for a future time.";
                } else {
                    $minutes ??= $span;
                    if ($date === '') {
                        $date = Tz::businessDate($start);
                    } elseif ($date !== Tz::businessDate($start)) {
                        $errors['businessDate'] = 'The interval does not start on this business date.';
                    }
                    if (is_int($minutes) && $minutes > $span) {
                        $errors['durationMinutes'] = "The duration can't exceed the $span-minute interval.";
                    }
                }
            }
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $errors['businessDate'] ??= 'Choose a date.';
        } elseif ($date > Tz::today()) {
            $errors['businessDate'] ??= "Work can't be logged for a future date.";
        }
        if (! is_int($minutes) || $minutes < 5 || $minutes > self::DAILY_CAP) {
            $errors['durationMinutes'] ??= 'Enter between 5 and 720 minutes.';
        }
        $description = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($description) < 5) {
            $errors['description'] = 'Describe the work (at least 5 characters).';
        }

        if (! isset($errors['businessDate']) && ! isset($errors['durationMinutes'])) {
            $day = WorkLog::query()->where('employee_id', $me)->whereDate('business_date', $date)->where('status', '!=', 'REJECTED')->get();
            $capError = self::capError($me, $date, $minutes, (string) $source, $day);
            if ($capError !== null) {
                $errors['durationMinutes'] = $capError;
            }
        }
        if ($start !== null && $end !== null && ! isset($errors['startAt']) && ! isset($errors['endAt'])) {
            $clash = WorkLog::query()->where('employee_id', $me)->where('status', '!=', 'REJECTED')
                ->whereNotNull('start_at')->whereNotNull('end_at')
                ->where('start_at', '<', $end)->where('end_at', '>', $start)->orderBy('start_at')->first();
            if ($clash !== null) {
                $tz = Ctx::timezone();
                $errors['startAt'] = sprintf('This overlaps another work log (%s–%s).', $clash->start_at->copy()->setTimezone($tz)->format('H:i'), $clash->end_at->copy()->setTimezone($tz)->format('H:i'));
            }
        }
        if ($errors) {
            Api::validation($errors);
        }

        return WorkLog::query()->create([
            'employee_id' => $me,
            'task_id' => $task->id,
            'business_date' => $date,
            'start_at' => $start,
            'end_at' => $end,
            'duration_minutes' => $minutes,
            'description' => $description,
            'source' => $source,
            'status' => 'SUBMITTED',
        ]);
    }

    /**
     * Daily reconciliation. Always: at most 12 hours of logs per business date. When the day's
     * attendance is final, logs for tracked work may not exceed the credited attendance minutes plus
     * the non-tracked work (meetings, offline work) a reviewer already approved for that day; a new
     * non-tracked entry is not capped by attendance because it only counts once approved.
     *
     * @param  Collection<int,WorkLog>  $day  the employee's non-rejected logs for the date
     */
    private static function capError(string $employeeId, string $date, int $minutes, string $source, Collection $day): ?string
    {
        $total = (int) $day->sum('duration_minutes') + $minutes;
        if ($total > self::DAILY_CAP) {
            return "This would bring $date to $total minutes, above the 12-hour daily cap. Logs must reconcile to attendance.";
        }
        if (in_array($source, self::NON_TRACKED, true)) {
            return null;
        }
        $attendance = DailyAttendance::query()->where('employee_id', $employeeId)->whereDate('business_date', $date)->first();
        if ($attendance === null || ! self::attendanceIsFinal($attendance)) {
            return null;
        }

        $approvedNonTracked = (int) $day->where('status', 'APPROVED')->whereIn('source', self::NON_TRACKED)->sum('approved_minutes');
        $available = (int) $attendance->credited_minutes + $approvedNonTracked;
        $counted = (int) $day->whereNotIn('source', self::NON_TRACKED)->sum('duration_minutes') + $approvedNonTracked + $minutes;
        if ($counted > $available) {
            return "This would bring $date to $counted logged minutes, above the $available minutes available from attendance plus approved non-tracked work. Log meetings or offline work with their own source so they can be approved.";
        }

        return null;
    }

    /** JSON integers and digit strings become ints; anything else is returned unchanged for validation. */
    private static function int(mixed $value): mixed
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : $value;
    }

    /** A day still open, auto-closed or without usable attendance data cannot bound the logs yet. */
    private static function attendanceIsFinal(DailyAttendance $attendance): bool
    {
        if ($attendance->provisional || in_array($attendance->status, ['INCOMPLETE', 'UNKNOWN'], true)) {
            return false;
        }

        return ! ($attendance->check_in !== null && $attendance->check_out === null);
    }

    /**
     * @param  array{scope?:?string,status?:?string,from?:?string,to?:?string}  $filters
     * @return array{items:list<array<string,mixed>>,assignable:list<array{id:string,title:string}>,canReview:bool}
     */
    public static function listing(array $filters): array
    {
        $me = Ctx::employeeId();
        $team = ($filters['scope'] ?? null) === 'team';

        $query = WorkLog::query();
        if ($team) {
            Authz::require('worklog.review');
            Authz::scopeToEmployees($query, 'worklog.review');
            if ($me !== null) {
                $query->where('employee_id', '!=', $me);
            }
        } elseif ($me === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('employee_id', $me);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $isDate = static fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        if ($isDate($filters['from'] ?? null)) {
            $query->whereDate('business_date', '>=', $filters['from']);
        }
        if ($isDate($filters['to'] ?? null)) {
            $query->whereDate('business_date', '<=', $filters['to']);
        }
        $logs = $query->orderByDesc('business_date')->orderBy('employee_id')->orderBy('created_at')->get();

        $titles = $logs->isEmpty() ? collect() : Task::withTrashed()->whereIn('id', $logs->pluck('task_id')->unique()->values())->pluck('title', 'id');
        $items = $logs->map(fn (WorkLog $log) => $log->toApi() + ['taskTitle' => $titles[$log->task_id] ?? ''])->values()->all();

        $assignable = [];
        if (! $team && $me !== null) {
            $assignable = Task::query()->where('assignee_id', $me)->whereNotIn('state', [...WorkAccess::TERMINAL, 'DRAFT'])
                ->orderBy('due_at')->orderBy('id')->get(['id', 'title'])
                ->map(fn (Task $t) => ['id' => $t->id, 'title' => $t->title])->values()->all();
        }

        return ['items' => $items, 'assignable' => $assignable, 'canReview' => Authz::can('worklog.review')];
    }

    /** @param  array<string,mixed>  $data  validated body: decision, approvedMinutes, reason */
    public static function decide(string $id, array $data): WorkLog
    {
        Authz::require('worklog.review');
        $log = WorkAccess::isUuid($id) ? WorkLog::query()->lockForUpdate()->find($id) : null;
        if ($log === null || ! Authz::canSeeEmployee('worklog.review', $log->employee_id)) {
            Api::notFound('Work log not found.');
        }
        $me = Ctx::employeeId();
        if ($log->employee_id === $me) {
            Api::forbidden("You can't review your own work log.");
        }
        if ($log->status !== 'SUBMITTED') {
            Api::invalidTransition('This work log was already reviewed.');
        }

        $decision = $data['decision'] ?? null;
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($decision === 'APPROVE') {
            $approved = self::int($data['approvedMinutes'] ?? null) ?? $log->duration_minutes;
            if (! is_int($approved) || $approved < 0 || $approved > $log->duration_minutes) {
                Api::validation(['approvedMinutes' => "Approve between 0 and {$log->duration_minutes} minutes."]);
            }
            $log->status = 'APPROVED';
            $log->approved_minutes = $approved;
        } elseif ($decision === 'REJECT') {
            if (mb_strlen($reason) < 3) {
                Api::validation(['reason' => 'A reason is required.']);
            }
            $log->status = 'REJECTED';
            $log->approved_minutes = 0;
        } else {
            Api::validation(['decision' => 'Choose approve or reject.']);
        }
        $log->reviewer_id = $me;
        $log->decision_reason = $reason !== '' ? mb_substr($reason, 0, 255) : null;
        $log->save();

        Audit::log('worklog.'.strtolower($decision), 'WorkLog', $log->id, [
            'reason' => $reason !== '' ? $reason : null,
            'after' => ['approvedMinutes' => $log->approved_minutes],
        ]);

        return $log;
    }
}
