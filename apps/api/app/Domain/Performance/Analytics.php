<?php

namespace App\Domain\Performance;

use App\Domain\Admin\Lookup;
use App\Models\ApprovalCredit;
use App\Models\DailyAttendance;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ReviewDecision;
use App\Models\RoleAssignment;
use App\Models\ScoreSnapshot;
use App\Models\Task;
use App\Models\Team;
use App\Models\TrackingSession;
use App\Models\WorkLog;
use App\Support\Api;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owner analytics: per-employee performance over a date range, with the previous equal-length range
 * for deltas and a daily (weekly past 90 days) time series. Read-only and organization-wide; the
 * caller needs `analytics.read` (owner by default, grantable as a capability).
 *
 * Every source is loaded in a handful of batched queries for the whole roster (no per-employee
 * queries) and bucketed in PHP by organization business date, so the same code runs on MariaDB and
 * SQLite without timezone functions in SQL.
 *
 * Definitions (all dates are organization business dates):
 *  - Completed task / accepted points: an active (non-reversed) approval credit dated in the range.
 *  - On time: the credit is no later than the task's due date. Tasks without a due date are never
 *    late and are left out of the on-time denominator.
 *  - Assigned: tasks (not draft / cancelled) assigned to the person that were open at the end of the
 *    range, were due in the range or were approved in the range.
 *  - Overdue: currently open tasks whose due date has passed (and falls before the end of the range).
 *  - Quality: average weighted rubric quality of review decisions on the person's submissions.
 *  - Attendance: materialized daily attendance; absent counts only settled (non-provisional) days.
 *  - Roster: ACTIVE employees plus employees OFFBOARDED during or after the range start; invited,
 *    suspended, soft-deleted and auditor-only accounts are left out.
 */
final class Analytics
{
    public const MAX_DAYS = 366;

    /** Ranges longer than this are bucketed by week. */
    public const DAILY_MAX_DAYS = 90;

    private const OPEN = ['ASSIGNED', 'IN_PROGRESS', 'REVISION_REQUESTED', 'BLOCKED'];

    private const METRICS = ['completed', 'points', 'onTime', 'dated', 'creditedMin', 'loggedMin', 'approvedLogMin', 'activeMin',
        'present', 'late', 'absent', 'leave', 'qualitySum', 'qualityN', 'reviews', 'revisions'];

    private string $tz;

    private string $today;

    private Carbon $now;

    public function __construct()
    {
        $this->tz = Ctx::timezone();
        $this->today = Tz::today($this->tz);
        $this->now = now();
    }

    /* ------------------------------------------------------------ input */

    /**
     * Validate and default the range (last 30 days ending today) and team filter.
     *
     * @return array{from:string,to:string,days:int,bucket:string,step:int,prevFrom:string,prevTo:string,teamId:?string}
     */
    public static function period(array $input): array
    {
        $today = Tz::today();
        $errors = [];
        $read = static function (string $key) use ($input, &$errors): ?string {
            $value = isset($input[$key]) && is_scalar($input[$key]) ? trim((string) $input[$key]) : '';
            if ($value === '') {
                return null;
            }
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $errors[$key] = 'Use a date like 2026-01-31.';

                return null;
            }

            return $value;
        };
        $to = $read('to') ?? $today;
        $from = $read('from') ?? Tz::addDays($to, -29);

        $teamId = isset($input['teamId']) && is_scalar($input['teamId']) && trim((string) $input['teamId']) !== '' ? trim((string) $input['teamId']) : null;
        if ($teamId !== null && ! Lookup::uuid($teamId)) {
            $errors['teamId'] = 'Choose a team from the list.';
        }
        if (! $errors && $from > $to) {
            $errors['to'] = 'The end date must not be before the start date.';
        }
        if (! $errors && Tz::daysBetween($from, $to) + 1 > self::MAX_DAYS) {
            $errors['from'] = 'Choose a range of at most '.self::MAX_DAYS.' days.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        $days = Tz::daysBetween($from, $to) + 1;
        $prevTo = Tz::addDays($from, -1);

        return [
            'from' => $from, 'to' => $to, 'days' => $days,
            'bucket' => $days > self::DAILY_MAX_DAYS ? 'week' : 'day',
            'step' => $days > self::DAILY_MAX_DAYS ? 7 : 1,
            'prevFrom' => Tz::addDays($prevTo, -($days - 1)), 'prevTo' => $prevTo,
            'teamId' => $teamId,
        ];
    }

    /* ------------------------------------------------------------ endpoints */

    public function overview(array $p): array
    {
        $roster = $this->roster($p['teamId'], $p['from']);
        $ids = $roster->pluck('id')->all();
        $buckets = $this->buckets($p);

        $cur = $this->daily($ids, $p['from'], $p['to']);
        $prev = $this->daily($ids, $p['prevFrom'], $p['prevTo']);
        $tasks = $this->taskCounts($ids, $p['from'], $p['to']);
        $prevTasks = $this->taskCounts($ids, $p['prevFrom'], $p['prevTo']);
        $scores = $this->latestScores($ids, $p['to']);
        $teams = Team::withTrashed()->pluck('name', 'id');
        $tracking = $cur['tracking'] || $prev['tracking'];

        $rows = [];
        $orgDaily = [];
        foreach ($roster as $employee) {
            $days = $cur['byEmployee'][$employee->id] ?? [];
            foreach ($days as $date => $metrics) {
                $orgDaily[$date] = self::merge($orgDaily[$date] ?? null, $metrics);
            }
            $totals = self::derive(self::total($days), $tracking);
            $perBucket = $this->bucketize($days, $buckets, $p, $tracking);
            $score = $scores[$employee->id] ?? null;
            $rows[] = $this->identity($employee, $teams) + [
                'tasksAssigned' => $tasks[$employee->id]['assigned'] ?? 0,
                'tasksCompleted' => $totals['tasksCompleted'],
                'tasksOverdue' => $tasks[$employee->id]['overdue'] ?? 0,
                'points' => $totals['pointsAccepted'],
                'onTimeRate' => $totals['onTimeRate'],
                'avgQuality' => $totals['avgQuality'],
                'reviews' => $totals['reviews'],
                'presentDays' => $totals['presentDays'],
                'lateDays' => $totals['lateDays'],
                'absentDays' => $totals['absentDays'],
                'leaveDays' => $totals['leaveDays'],
                'attendanceRate' => $totals['attendanceRate'],
                'creditedHours' => $totals['hoursWorked'],
                'loggedHours' => $totals['hoursLogged'],
                'approvedLogHours' => $totals['approvedLogHours'],
                'activeHours' => $totals['activeHours'],
                'score' => $score ? self::scoreValue($score) : null,
                'scoreStatus' => $score?->status,
                'trend' => array_map(static fn (array $b) => $b['points'], $perBucket),
                'trends' => [
                    'tasksCompleted' => array_map(static fn (array $b) => $b['tasksCompleted'], $perBucket),
                    'hoursWorked' => array_map(static fn (array $b) => $b['hoursWorked'], $perBucket),
                    'hoursLogged' => array_map(static fn (array $b) => $b['hoursLogged'], $perBucket),
                    'onTimeRate' => array_map(static fn (array $b) => $b['onTimeRate'], $perBucket),
                ],
            ];
        }
        usort($rows, static fn (array $a, array $b) => [$b['points'], $b['tasksCompleted'], $a['name']] <=> [$a['points'], $a['tasksCompleted'], $b['name']]);

        $curTotals = self::grand($cur['byEmployee']);
        $prevTotals = self::grand($prev['byEmployee']);
        $curTotals['assigned'] = array_sum(array_column($tasks, 'assigned'));
        $prevTotals['assigned'] = array_sum(array_column($prevTasks, 'assigned'));

        $series = [];
        foreach ($this->bucketize($orgDaily, $buckets, $p, $tracking) as $i => $values) {
            $series[] = $buckets[$i] + $values;
        }

        return [
            'range' => $this->rangeMeta($p),
            'teamId' => $p['teamId'],
            'trackingAvailable' => $tracking,
            'kpis' => $this->kpis($curTotals, $prevTotals, $tracking) + [
                'employees' => ['value' => count($rows), 'previous' => null],
                'overdueTasks' => ['value' => array_sum(array_column($tasks, 'overdue')), 'previous' => null],
            ],
            'series' => $series,
            'employees' => $rows,
            'teams' => Team::query()->orderBy('name')->get(['id', 'name'])->map(static fn (Team $t) => ['id' => $t->id, 'name' => $t->name])->values()->all(),
        ];
    }

    public function employee(string $id, array $p): array
    {
        $employee = Lookup::uuid($id) ? Employee::query()->whereKey($id)->where('employment_status', '!=', 'INVITED')->first() : null;
        if ($employee === null) {
            Api::notFound('Employee not found.');
        }
        $teams = Team::withTrashed()->pluck('name', 'id');
        $buckets = $this->buckets($p);
        [$start, $end] = $this->bounds($p['from'], $p['to']);

        $cur = $this->daily([$employee->id], $p['from'], $p['to']);
        $prev = $this->daily([$employee->id], $p['prevFrom'], $p['prevTo']);
        $tracking = $cur['tracking'] || $prev['tracking'];
        $days = $cur['byEmployee'][$employee->id] ?? [];
        $counts = $this->taskCounts([$employee->id], $p['from'], $p['to'])[$employee->id] ?? ['assigned' => 0, 'overdue' => 0];
        $prevCounts = $this->taskCounts([$employee->id], $p['prevFrom'], $p['prevTo'])[$employee->id] ?? ['assigned' => 0, 'overdue' => 0];
        $curTotals = self::total($days) + ['assigned' => $counts['assigned']];
        $prevTotals = self::total($prev['byEmployee'][$employee->id] ?? []) + ['assigned' => $prevCounts['assigned']];

        $series = [];
        foreach ($this->bucketize($days, $buckets, $p, $tracking) as $i => $values) {
            $series[] = $buckets[$i] + $values;
        }

        // Tasks in range, with the credit (if approved in range) and its review quality.
        $taskRows = $this->tasksInRange([$employee->id], $start, $end)->orderByDue()->orderBy('id')
            ->get(['id', 'title', 'project_id', 'state', 'due_at', 'baseline_points']);
        $credits = ApprovalCredit::query()->whereIn('task_id', $taskRows->pluck('id'))->where('credited_employee_id', $employee->id)
            ->whereNull('reversed_at')->whereNull('reversal_of')->where('credited_at', '>=', $start)->where('credited_at', '<', $end)
            ->orderBy('credited_at')->get(['task_id', 'submission_id', 'credited_at', 'points'])->keyBy('task_id');
        $quality = ReviewDecision::query()->whereIn('submission_id', $credits->pluck('submission_id'))->pluck('weighted_quality', 'submission_id');
        $projects = Project::withTrashed()->whereIn('id', $taskRows->pluck('project_id')->unique())->pluck('name', 'id');
        $tasks = [];
        foreach ($taskRows as $task) {
            $credit = $credits->get($task->id);
            $q = $credit ? ($quality[$credit->submission_id] ?? null) : null;
            $tasks[] = [
                'id' => $task->id,
                'title' => $task->title,
                'projectId' => $task->project_id,
                'project' => $projects[$task->project_id] ?? '—',
                'state' => $task->state,
                'dueAt' => Api::ts($task->due_at),
                'points' => self::num($credit ? $credit->points : $task->baseline_points),
                'approvedAt' => $credit ? Api::ts($credit->credited_at) : null,
                'onTime' => $credit && $task->due_at !== null ? $credit->credited_at->lte($task->due_at) : null,
                'overdue' => in_array($task->state, self::OPEN, true) && $task->isOverdueAt($this->now),
                'quality' => $q === null ? null : self::num($q),
            ];
        }

        // Review history on the person's submissions.
        $decisions = ReviewDecision::query()
            ->join('submissions', 'submissions.id', '=', 'review_decisions.submission_id')
            ->where('submissions.author_id', $employee->id)
            ->where('review_decisions.decided_at', '>=', $start)->where('review_decisions.decided_at', '<', $end)
            ->orderByDesc('review_decisions.decided_at')
            ->get(['review_decisions.id', 'review_decisions.task_id', 'review_decisions.reviewer_id', 'review_decisions.decision', 'review_decisions.weighted_quality',
                'review_decisions.rubric_scores', 'review_decisions.decided_at', 'submissions.sequence']);
        $titles = Task::withTrashed()->whereIn('id', $decisions->pluck('task_id')->unique())->pluck('title', 'id');
        $names = Employee::withTrashed()->whereIn('id', $decisions->pluck('reviewer_id')->unique())->pluck('display_name', 'id');
        $reviews = $decisions->map(fn (ReviewDecision $d) => [
            'id' => $d->id,
            'taskId' => $d->task_id,
            'task' => $titles[$d->task_id] ?? '—',
            'submission' => (int) $d->getAttribute('sequence'),
            'decision' => $d->decision,
            'quality' => $d->weighted_quality === null ? null : self::num($d->weighted_quality),
            'rubricScores' => is_array($d->rubric_scores) ? $d->rubric_scores : (json_decode((string) $d->rubric_scores, true) ?: null),
            'reviewer' => $names[$d->reviewer_id] ?? '—',
            'decidedAt' => Api::ts($d->decided_at),
        ])->values()->all();

        // Attendance calendar.
        $attendance = DailyAttendance::query()->where('employee_id', $employee->id)
            ->whereDate('business_date', '>=', $p['from'])->whereDate('business_date', '<=', min($p['to'], $this->today))
            ->orderBy('business_date')->get(['business_date', 'status', 'credited_minutes', 'scheduled_minutes', 'flags', 'check_in', 'scheduled_start', 'provisional'])
            ->map(static fn (DailyAttendance $d) => [
                'date' => $d->business_date->toDateString(),
                'status' => $d->status,
                'creditedMinutes' => (int) $d->credited_minutes,
                'scheduledMinutes' => (int) $d->scheduled_minutes,
                'lateMinutes' => self::lateMinutes($d),
                'provisional' => (bool) $d->provisional,
            ])->values()->all();

        $snapshot = $this->latestScores([$employee->id], $p['to'])[$employee->id] ?? null;

        return [
            'employee' => $this->identity($employee, $teams),
            'range' => $this->rangeMeta($p),
            'trackingAvailable' => $tracking,
            'kpis' => $this->kpis($curTotals, $prevTotals, $tracking) + [
                'overdueTasks' => ['value' => $counts['overdue'], 'previous' => null],
            ],
            'series' => $series,
            'tasks' => $tasks,
            'reviews' => $reviews,
            'attendance' => $attendance,
            'score' => $snapshot ? [
                'periodStart' => $snapshot->period_start?->toDateString(),
                'periodEnd' => $snapshot->period_end?->toDateString(),
                'score' => self::scoreValue($snapshot),
                'status' => $snapshot->status,
                'coverage' => self::num((float) $snapshot->coverage_weight),
                'components' => array_map(static fn (array $c) => [
                    'key' => $c['key'] ?? '',
                    'label' => $c['label'] ?? ($c['key'] ?? ''),
                    'weight' => isset($c['weight']) ? (float) $c['weight'] : null,
                    'value' => isset($c['value']) ? self::num($c['value']) : null,
                ], array_values($snapshot->components ?? [])),
            ] : null,
        ];
    }

    /* ------------------------------------------------------------ roster */

    /** @return Collection<int,Employee> */
    private function roster(?string $teamId, string $from): Collection
    {
        $employees = Employee::query()
            ->where(fn (Builder $q) => $q->where('employment_status', 'ACTIVE')
                ->orWhere(fn (Builder $o) => $o->where('employment_status', 'OFFBOARDED')->whereNotNull('end_date')->whereDate('end_date', '>=', $from)))
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->orderBy('display_name')->orderBy('id')
            ->get(['id', 'user_id', 'display_name', 'title', 'team_id', 'avatar_color', 'employment_status', 'employee_code']);

        // Leave out accounts whose only role is AUDITOR (external reviewers are not workforce).
        $userIds = $employees->pluck('user_id')->filter()->values();
        if ($userIds->isNotEmpty()) {
            $today = $this->now->toDateString();
            $roles = RoleAssignment::query()->whereIn('user_id', $userIds)
                ->whereDate('valid_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
                ->get(['user_id', 'role'])->groupBy('user_id')
                ->map(static fn (Collection $rows) => $rows->pluck('role')->unique()->values()->all());
            $employees = $employees->reject(static fn (Employee $e) => $e->user_id !== null && ($roles[$e->user_id] ?? null) === ['AUDITOR'])->values();
        }

        return $employees;
    }

    private function identity(Employee $employee, Collection $teams): array
    {
        return [
            'id' => $employee->id,
            'name' => $employee->display_name,
            'employeeCode' => $employee->employee_code,
            'title' => (string) $employee->title,
            'teamId' => $employee->team_id,
            'team' => $employee->team_id ? ($teams[$employee->team_id] ?? null) : null,
            'avatarColor' => $employee->avatar_color,
            'status' => $employee->employment_status,
        ];
    }

    /* ------------------------------------------------------------ collection */

    /** UTC bounds of a business-date range. @return array{0:Carbon,1:Carbon} */
    private function bounds(string $from, string $to): array
    {
        return [Tz::zonedToUtc($from, '00:00', $this->tz), Tz::zonedToUtc(Tz::addDays($to, 1), '00:00', $this->tz)];
    }

    private function date(\DateTimeInterface|string $instant): string
    {
        return Tz::businessDate($instant, $this->tz);
    }

    /**
     * Daily raw metrics per employee: [employeeId => [date => [metric => number]]], plus whether any
     * tracking session exists in the range.
     *
     * @param  list<string>  $ids
     * @return array{byEmployee:array<string,array<string,array<string,float|int>>>,tracking:bool}
     */
    private function daily(array $ids, string $from, string $to): array
    {
        $out = [];
        if ($ids === []) {
            return ['byEmployee' => [], 'tracking' => false];
        }
        [$start, $end] = $this->bounds($from, $to);
        $add = static function (string $id, string $date, string $key, int|float $value) use (&$out): void {
            $out[$id][$date][$key] = ($out[$id][$date][$key] ?? 0) + $value;
        };

        // Accepted output: one active credit per task baseline; the task's due date decides on-time.
        $credits = ApprovalCredit::query()
            ->join('tasks', 'tasks.id', '=', 'approval_credits.task_id')
            ->whereNull('tasks.deleted_at')
            ->whereNull('approval_credits.reversed_at')->whereNull('approval_credits.reversal_of')
            ->whereIn('approval_credits.credited_employee_id', $ids)
            ->where('approval_credits.credited_at', '>=', $start)->where('approval_credits.credited_at', '<', $end)
            ->toBase()->get(['approval_credits.credited_employee_id as eid', 'approval_credits.credited_at as at', 'approval_credits.points as points', 'tasks.due_at as due']);
        foreach ($credits as $c) {
            $at = Carbon::parse($c->at, 'UTC');
            $date = $this->date($at);
            $add($c->eid, $date, 'completed', 1);
            $add($c->eid, $date, 'points', (float) $c->points);
            if ($c->due !== null) {
                $add($c->eid, $date, 'dated', 1);
                $add($c->eid, $date, 'onTime', $at->lte(Carbon::parse($c->due, 'UTC')) ? 1 : 0);
            }
        }

        // Review quality on the person's own submissions.
        $reviews = ReviewDecision::query()
            ->join('submissions', 'submissions.id', '=', 'review_decisions.submission_id')
            ->whereIn('submissions.author_id', $ids)
            ->where('review_decisions.decided_at', '>=', $start)->where('review_decisions.decided_at', '<', $end)
            ->toBase()->get(['submissions.author_id as eid', 'review_decisions.decided_at as at', 'review_decisions.weighted_quality as quality', 'review_decisions.decision as decision']);
        foreach ($reviews as $r) {
            $date = $this->date(Carbon::parse($r->at, 'UTC'));
            $add($r->eid, $date, 'reviews', 1);
            if ($r->decision === 'REQUEST_REVISION') {
                $add($r->eid, $date, 'revisions', 1);
            }
            if ($r->quality !== null) {
                $add($r->eid, $date, 'qualitySum', (float) $r->quality);
                $add($r->eid, $date, 'qualityN', 1);
            }
        }

        // Attendance (materialized daily summaries), up to today.
        $attendance = DailyAttendance::query()->whereIn('employee_id', $ids)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', min($to, $this->today))
            ->get(['employee_id', 'business_date', 'status', 'credited_minutes', 'flags', 'provisional']);
        foreach ($attendance as $d) {
            $date = $d->business_date->toDateString();
            $add($d->employee_id, $date, 'creditedMin', (int) $d->credited_minutes);
            switch ($d->status) {
                case 'PRESENT':
                case 'LATE':
                case 'INCOMPLETE':
                    $add($d->employee_id, $date, 'present', 1);
                    if ($d->status === 'LATE' || self::flagLate($d->flags) !== null) {
                        $add($d->employee_id, $date, 'late', 1);
                    }
                    break;
                case 'LEAVE':
                    $add($d->employee_id, $date, 'leave', 1);
                    break;
                case 'ABSENT':
                case 'UNKNOWN':
                    if (! $d->provisional) {
                        $add($d->employee_id, $date, 'absent', 1);
                    }
                    break;
            }
        }

        // Work logs (rejected logs are not counted), summed per person and business date in SQL.
        $logs = WorkLog::query()->whereIn('employee_id', $ids)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->where('status', '!=', 'REJECTED')
            ->groupBy('employee_id', 'business_date')
            ->selectRaw("employee_id, business_date, SUM(duration_minutes) AS logged, SUM(CASE WHEN status = 'APPROVED' THEN COALESCE(approved_minutes, 0) ELSE 0 END) AS approved")
            ->toBase()->get();
        foreach ($logs as $l) {
            $date = substr((string) $l->business_date, 0, 10);
            $add($l->employee_id, $date, 'loggedMin', (int) $l->logged);
            $add($l->employee_id, $date, 'approvedLogMin', (int) $l->approved);
        }

        // Active tracked minutes, dated by session start.
        $sessions = TrackingSession::query()->whereIn('employee_id', $ids)
            ->where('started_at', '>=', $start)->where('started_at', '<', $end)
            ->toBase()->get(['employee_id', 'started_at', 'active_minutes']);
        foreach ($sessions as $s) {
            $add($s->employee_id, $this->date(Carbon::parse($s->started_at, 'UTC')), 'activeMin', (int) $s->active_minutes);
        }

        return ['byEmployee' => $out, 'tracking' => $sessions->isNotEmpty()];
    }

    /**
     * Tasks "in play" for the range: not draft or cancelled, created before its end, and either still
     * open, due inside it or approved inside it.
     *
     * @param  list<string>  $ids
     */
    private function tasksInRange(array $ids, Carbon $start, Carbon $end): Builder
    {
        return Task::query()->whereIn('assignee_id', $ids)
            ->whereNotIn('state', ['DRAFT', 'CANCELLED'])
            ->where('created_at', '<', $end)
            ->where(function (Builder $q) use ($start, $end): void {
                $q->whereIn('state', [...self::OPEN, 'SUBMITTED'])
                    ->orWhere(fn (Builder $d) => $d->whereNotNull('due_at')->where('due_at', '>=', $start)->where('due_at', '<', $end))
                    ->orWhereExists(fn ($c) => $c->select(DB::raw(1))->from('approval_credits')
                        ->whereColumn('approval_credits.task_id', 'tasks.id')
                        ->whereNull('approval_credits.reversed_at')->whereNull('approval_credits.reversal_of')
                        ->where('approval_credits.credited_at', '>=', $start)->where('approval_credits.credited_at', '<', $end));
            });
    }

    /** @return array<string,array{assigned:int,overdue:int}> */
    private function taskCounts(array $ids, string $from, string $to): array
    {
        if ($ids === []) {
            return [];
        }
        [$start, $end] = $this->bounds($from, $to);
        $overdueBefore = $end->lt($this->now) ? $end : $this->now;
        $rows = $this->tasksInRange($ids, $start, $end)
            ->groupBy('assignee_id')
            ->selectRaw('assignee_id, COUNT(*) AS assigned, SUM(CASE WHEN state IN (?, ?, ?, ?) AND due_at IS NOT NULL AND due_at < ? THEN 1 ELSE 0 END) AS overdue',
                [...self::OPEN, $overdueBefore->copy()->utc()->format('Y-m-d H:i:s')])
            ->toBase()->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->assignee_id] = ['assigned' => (int) $r->assigned, 'overdue' => (int) $r->overdue];
        }

        return $out;
    }

    /** Latest score snapshot per employee that started on or before the range end. @return array<string,ScoreSnapshot> */
    private function latestScores(array $ids, string $to): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $snapshots = ScoreSnapshot::query()->whereIn('employee_id', $ids)->whereDate('period_start', '<=', $to)
            ->orderByDesc('period_end')->orderByDesc('computed_at')->get();
        foreach ($snapshots as $s) {
            $out[$s->employee_id] ??= $s;
        }

        return $out;
    }

    /* ------------------------------------------------------------ aggregation */

    /** @return list<array{start:string,end:string}> */
    private function buckets(array $p): array
    {
        $out = [];
        for ($d = $p['from']; $d <= $p['to']; $d = Tz::addDays($d, $p['step'])) {
            $end = Tz::addDays($d, $p['step'] - 1);
            $out[] = ['start' => $d, 'end' => $end > $p['to'] ? $p['to'] : $end];
        }

        return $out;
    }

    /**
     * Derived values per bucket.
     *
     * @param  array<string,array<string,int|float>>  $days
     * @return list<array<string,mixed>>
     */
    private function bucketize(array $days, array $buckets, array $p, bool $tracking): array
    {
        $raw = array_fill(0, count($buckets), []);
        foreach ($days as $date => $metrics) {
            $i = intdiv(Tz::daysBetween($p['from'], $date), $p['step']);
            if ($i >= 0 && $i < count($buckets)) {
                $raw[$i] = self::merge($raw[$i], $metrics);
            }
        }

        return array_map(static function (array $m) use ($tracking): array {
            $d = self::derive(self::total([$m]), $tracking);

            return [
                'tasksCompleted' => $d['tasksCompleted'],
                'points' => $d['pointsAccepted'],
                'hoursWorked' => $d['hoursWorked'],
                'hoursLogged' => $d['hoursLogged'],
                'activeHours' => $d['activeHours'],
                'onTimeRate' => $d['onTimeRate'],
                'avgQuality' => $d['avgQuality'],
            ];
        }, $raw);
    }

    /** Totals over every employee and day. */
    private static function grand(array $byEmployee): array
    {
        $t = self::total([]);
        foreach ($byEmployee as $days) {
            $t = self::merge($t, self::total($days));
        }

        return $t;
    }

    private static function merge(?array $a, array $b): array
    {
        $a ??= [];
        foreach ($b as $k => $v) {
            $a[$k] = ($a[$k] ?? 0) + $v;
        }

        return $a;
    }

    /** @param iterable<array<string,int|float>> $days */
    private static function total(iterable $days): array
    {
        $t = array_fill_keys(self::METRICS, 0);
        foreach ($days as $m) {
            foreach ($m as $k => $v) {
                $t[$k] = ($t[$k] ?? 0) + $v;
            }
        }

        return $t;
    }

    private static function derive(array $t, bool $tracking): array
    {
        $scheduled = $t['present'] + $t['absent'];

        return [
            'tasksCompleted' => (int) $t['completed'],
            'pointsAccepted' => self::num($t['points']),
            'onTimeRate' => $t['dated'] > 0 ? self::num($t['onTime'] / $t['dated'] * 100, 1) : null,
            'avgQuality' => $t['qualityN'] > 0 ? self::num($t['qualitySum'] / $t['qualityN'], 1) : null,
            'reviews' => (int) $t['reviews'],
            'revisions' => (int) $t['revisions'],
            'hoursWorked' => self::num($t['creditedMin'] / 60, 1),
            'hoursLogged' => self::num($t['loggedMin'] / 60, 1),
            'approvedLogHours' => self::num($t['approvedLogMin'] / 60, 1),
            'activeHours' => $tracking ? self::num($t['activeMin'] / 60, 1) : null,
            'presentDays' => (int) $t['present'],
            'lateDays' => (int) $t['late'],
            'absentDays' => (int) $t['absent'],
            'leaveDays' => (int) $t['leave'],
            'attendanceRate' => $scheduled > 0 ? self::num($t['present'] / $scheduled * 100, 1) : null,
        ];
    }

    /** KPI cards: value for the range and for the previous equal-length range. */
    private function kpis(array $cur, array $prev, bool $tracking): array
    {
        $c = self::derive($cur, $tracking);
        $p = self::derive($prev, $tracking);
        $out = [];
        foreach (['tasksCompleted', 'pointsAccepted', 'onTimeRate', 'avgQuality', 'hoursWorked', 'hoursLogged', 'approvedLogHours', 'activeHours', 'attendanceRate', 'lateDays', 'absentDays', 'revisions'] as $key) {
            $out[$key] = ['value' => $c[$key], 'previous' => $p[$key]];
        }
        $out['tasksAssigned'] = ['value' => (int) ($cur['assigned'] ?? 0), 'previous' => (int) ($prev['assigned'] ?? 0)];

        return $out;
    }

    private function rangeMeta(array $p): array
    {
        return [
            'from' => $p['from'], 'to' => $p['to'], 'days' => $p['days'], 'bucket' => $p['bucket'],
            'previous' => ['from' => $p['prevFrom'], 'to' => $p['prevTo']],
            'timezone' => $this->tz,
            'generatedAt' => Api::ts($this->now),
        ];
    }

    /* ------------------------------------------------------------ helpers */

    private static function scoreValue(ScoreSnapshot $s): ?float
    {
        $value = $s->override['score'] ?? $s->weighted_score;

        return $value === null ? null : (float) self::num($value, 1);
    }

    private static function flagLate(mixed $flags): ?int
    {
        foreach (is_array($flags) ? $flags : [] as $flag) {
            if (is_string($flag) && preg_match('/Late by (\d+)m/', $flag, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    private static function lateMinutes(DailyAttendance $d): int
    {
        $flag = self::flagLate($d->flags);
        if ($flag !== null) {
            return $flag;
        }
        if ($d->status === 'LATE' && $d->check_in !== null && $d->scheduled_start !== null) {
            return max(0, (int) round(($d->check_in->getTimestamp() - $d->scheduled_start->getTimestamp()) / 60));
        }

        return 0;
    }

    /** JSON number without float noise: whole values become integers. */
    private static function num(int|float|string|null $value, int $decimals = 2): int|float|null
    {
        if ($value === null) {
            return null;
        }
        $rounded = round((float) $value, $decimals);

        return floor($rounded) === $rounded ? (int) $rounded : $rounded;
    }
}
