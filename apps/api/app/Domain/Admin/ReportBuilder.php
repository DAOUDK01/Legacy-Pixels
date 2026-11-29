<?php

namespace App\Domain\Admin;

use App\Models\ApprovalCredit;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\CoverageGap;
use App\Models\DailyAttendance;
use App\Models\Device;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ReviewDecision;
use App\Models\ScoreSnapshot;
use App\Models\Submission;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\Team;
use App\Models\TrackingSession;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds every report of specification section 16 from the database, inside the caller's
 * authorization scope. The screen, the CSV export and the PDF export all call build(), so an export
 * can never contain more than the screen.
 *
 * Scope rules:
 *  - `report.read:organization` sees every employee; `report.read:team` sees the manager's own
 *    employees (Authz::visibleEmployees) and projects (Authz::visibleProjectIds).
 *  - Team / project / employee / status filters are applied inside that scope. Asking for a team,
 *    project or employee outside it yields no rows — never an error that confirms the record exists,
 *    and never an aggregate that includes it.
 *  - Names of people outside the scope are rendered as "Restricted".
 *  - Monitoring, score and payroll reports additionally require their own permission.
 */
final class ReportBuilder
{
    private const OPEN_WORK = ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'REVISION_REQUESTED', 'BLOCKED'];

    private const GB = 1024 ** 3;

    private string $tz;

    private string $today;

    private Carbon $now;

    /** @var array{from:string,to:string,team:?string,project:?string,employee:?string,status:?string} */
    private array $f;

    /** True for organization-wide report access. */
    private bool $org;

    /** True when a team or employee filter narrows the people in scope. */
    private bool $filtered;

    /** @var Collection<int,Employee> visible, non-invited employees after the team/employee filters */
    private Collection $emps;

    /** @var array<string,true> ids of $emps */
    private array $empIds = [];

    /** @var array<string,string> id => name of every employee the caller may see in reports */
    private array $names = [];

    /** @var list<string> */
    private array $notes = [];

    /* ------------------------------------------------------------ entry points */

    /**
     * Validate and default report filters (query string or export body).
     *
     * @return array{from:string,to:string,team:?string,project:?string,employee:?string,status:?string}
     */
    public static function filters(array $input): array
    {
        $today = Tz::today();
        $errors = [];
        $text = static fn (string $key): ?string => isset($input[$key]) && is_scalar($input[$key]) && trim((string) $input[$key]) !== '' ? trim((string) $input[$key]) : null;
        $date = static function (string $key) use ($text, &$errors): ?string {
            $value = $text($key);
            if ($value === null) {
                return null;
            }
            $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) ? [(int) $m[2], (int) $m[3], (int) $m[1]] : null;
            if ($parts === null || ! checkdate(...$parts)) {
                $errors[$key] = 'Use a date like 2026-01-31.';

                return null;
            }

            return $value;
        };

        $to = $date('to') ?? $today;
        $from = $date('from') ?? Tz::addDays(min($to, $today), -30);

        $f = ['from' => $from, 'to' => $to];
        foreach (['team', 'project', 'employee'] as $key) {
            $value = $text($key);
            if ($value !== null && ! Lookup::uuid($value)) {
                $errors[$key] = 'Choose a value from the list.';
            }
            $f[$key] = $value;
        }
        $status = $text('status');
        if ($status !== null) {
            $status = strtoupper($status);
            if (! preg_match('/^[A-Z][A-Z_]{0,39}$/', $status)) {
                $errors['status'] = 'Use a state such as IN_PROGRESS.';
            }
        }
        $f['status'] = $status;
        if (! $errors && $from > $to) {
            $errors['to'] = 'The end date must not be before the start date.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        return $f;
    }

    /**
     * @param  array<string,mixed>  $input  raw filters
     * @return array{key:string,title:string,meta:array,columns:list<array>,rows:list<array>,notes:list<string>}
     */
    public static function build(string $key, array $input): array
    {
        $catalog = ReportCatalog::find($key) ?? Api::notFound('Unknown report.');
        if (isset($catalog['requires']) && ! Authz::can($catalog['requires'])) {
            Api::forbidden('This report requires payroll access.');
        }
        $builder = new self(self::filters($input));
        [$columns, $rows] = match ($key) {
            'task-status-aging' => $builder->taskStatusAging(),
            'project-progress' => $builder->projectProgress(),
            'output-accepted' => $builder->outputAccepted(),
            'review-turnaround' => $builder->reviewTurnaround(),
            'revision-reasons' => $builder->revisionReasons(),
            'workload' => $builder->workload(),
            'attendance-summary' => $builder->attendanceSummary(),
            'leave-ledger' => $builder->leaveLedger(),
            'overtime-vs-actual' => $builder->overtimeVsActual(),
            'monitoring-coverage' => $builder->monitoringCoverage(),
            'score-components' => $builder->scoreComponents(),
            'payroll-register' => $builder->payrollRegister(),
            'asset-custody' => $builder->assetCustody(),
            'storage-utilization' => $builder->storageUtilization(),
        };

        $final = $builder->f['to'] < $builder->today && ! in_array($key, ['task-status-aging', 'workload'], true);
        $stamp = Api::ts($builder->now);

        return [
            'key' => $key,
            'title' => $catalog['title'],
            'meta' => [
                'timezone' => $builder->tz,
                'generatedAt' => $stamp,
                'dataCutoff' => $stamp,
                'policyVersion' => (int) (Ctx::org()?->active_policy_version ?? 0),
                'state' => $final ? 'FINAL' : 'PROVISIONAL',
            ],
            'columns' => $columns,
            'rows' => $rows,
            'notes' => $builder->notes,
        ];
    }

    private function __construct(array $filters)
    {
        $this->f = $filters;
        $this->tz = Ctx::timezone();
        $this->now = now();
        $this->today = Tz::today();
        $this->org = Authz::scopeOf('report.read') === 'organization';
        $this->filtered = $filters['team'] !== null || $filters['employee'] !== null;

        $visible = Authz::visibleEmployees('report.read');
        $all = Employee::query()->orderBy('display_name')->orderBy('id')->get();
        $this->emps = collect();
        foreach ($all as $employee) {
            if ($visible !== 'all' && ! in_array($employee->id, $visible, true)) {
                continue;
            }
            $this->names[$employee->id] = $employee->display_name;
            if ($employee->employment_status === 'INVITED'
                || ($filters['team'] !== null && $employee->team_id !== $filters['team'])
                || ($filters['employee'] !== null && $employee->id !== $filters['employee'])) {
                continue;
            }
            $this->emps->push($employee);
            $this->empIds[$employee->id] = true;
        }
    }

    /* ------------------------------------------------------------ helpers */

    private static function col(string $key, string $label, bool $right = false): array
    {
        return $right ? ['key' => $key, 'label' => $label, 'align' => 'right'] : ['key' => $key, 'label' => $label];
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

    /** Name of a person in scope, "Restricted" for anyone else, "—" when there is nobody. */
    private function label(?string $employeeId): string
    {
        return $employeeId === null ? '—' : ($this->names[$employeeId] ?? 'Restricted');
    }

    /** May rows attributed to this employee appear? */
    private function inScope(?string $employeeId): bool
    {
        if ($employeeId === null) {
            return $this->org && ! $this->filtered;
        }

        return ($this->org && ! $this->filtered) ? true : isset($this->empIds[$employeeId]);
    }

    /** @return list<string> */
    private function scopeIds(): array
    {
        return array_keys($this->empIds);
    }

    private function date(\DateTimeInterface|string|null $instant): ?string
    {
        return $instant === null ? null : Tz::businessDate($instant, $this->tz);
    }

    /** UTC bounds of the filter period, which is expressed in organization business dates. */
    private function periodBounds(): array
    {
        return [Tz::zonedToUtc($this->f['from'], '00:00', $this->tz), Tz::zonedToUtc(Tz::addDays($this->f['to'], 1), '00:00', $this->tz)];
    }

    private function inPeriod(Builder $query, string $column): Builder
    {
        [$start, $end] = $this->periodBounds();

        return $query->where($column, '>=', $start)->where($column, '<', $end);
    }

    /** Tasks the caller may see in reports, after the project / team / employee filters. */
    private function taskQuery(): Builder
    {
        $query = Task::query();
        if ($this->f['project'] !== null) {
            $query->where('project_id', $this->f['project']);
        }
        if ($this->filtered) {
            return $query->whereIn('assignee_id', $this->scopeIds());
        }
        if (! $this->org) {
            $projects = Authz::visibleProjectIds();
            $people = array_keys($this->names);
            $query->where(function (Builder $q) use ($projects, $people): void {
                $q->whereIn('assignee_id', $people);
                // Unassigned work is shown only inside projects the caller can open.
                if ($projects === 'all') {
                    $q->orWhereNull('assignee_id');
                } elseif ($projects !== []) {
                    $q->orWhere(fn (Builder $u) => $u->whereNull('assignee_id')->whereIn('project_id', $projects));
                }
            });
        }

        return $query;
    }

    /* ------------------------------------------------------------ delivery */

    private function taskStatusAging(): array
    {
        $columns = [self::col('task', 'Task'), self::col('project', 'Project'), self::col('assignee', 'Assignee'), self::col('state', 'State'),
            self::col('daysInState', 'Days in state', true), self::col('due', 'Due (current)'), self::col('baselineDue', 'Due (baseline)'), self::col('overdue', 'Overdue')];

        $tasks = $this->taskQuery()->whereNotIn('state', ['COMPLETED', 'CANCELLED'])
            ->when($this->f['status'] !== null, fn (Builder $q) => $q->where('state', $this->f['status']))
            ->orderBy('due_at')->orderBy('title')->orderBy('id')->get();
        $codes = Project::withTrashed()->pluck('code', 'id');
        $last = TaskEvent::query()->whereIn('task_id', $tasks->pluck('id'))->selectRaw('task_id, MAX(occurred_at) AS last_at')->groupBy('task_id')->toBase()->pluck('last_at', 'task_id');

        $rows = [];
        foreach ($tasks as $task) {
            $lastAt = isset($last[$task->id]) ? Carbon::parse($last[$task->id], 'UTC') : null;
            $rows[] = [
                'task' => $task->title,
                'project' => $codes[$task->project_id] ?? '—',
                'assignee' => $this->label($task->assignee_id),
                'state' => $task->state,
                'daysInState' => $lastAt === null ? null : max(0, intdiv(max(0, $this->now->getTimestamp() - $lastAt->getTimestamp()), 86400)),
                'due' => $this->date($task->due_at),
                'baselineDue' => $this->date($task->baseline_due_at),
                'overdue' => $task->due_at->lt($this->now) && ! in_array($task->state, ['SUBMITTED', 'APPROVED'], true) ? 'Yes' : 'No',
            ];
        }

        return [$columns, $rows];
    }

    private function projectProgress(): array
    {
        $columns = [self::col('code', 'Code'), self::col('name', 'Project'), self::col('manager', 'Manager'), self::col('state', 'State'),
            self::col('tasks', 'Tasks', true), self::col('done', 'Accepted/closed', true), self::col('pct', '% complete', true),
            self::col('pendingReviews', 'Pending reviews', true), self::col('plannedEnd', 'Planned end')];

        $query = Project::query()
            ->when($this->f['project'] !== null, fn (Builder $q) => $q->where('id', $this->f['project']))
            ->when($this->f['status'] !== null, fn (Builder $q) => $q->where('state', $this->f['status']));
        if (! $this->org) {
            $visible = Authz::visibleProjectIds();
            if ($visible !== 'all') {
                $query->whereIn('id', $visible);
            }
        }
        if ($this->filtered) {
            $today = $this->now->toDateString();
            $query->whereIn('id', ProjectMember::query()->select('project_id')->whereIn('employee_id', $this->scopeIds())
                ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today)));
        }
        $projects = $query->orderBy('code')->get();

        $counts = [];
        $grouped = Task::query()->whereIn('project_id', $projects->pluck('id'))->where('state', '!=', 'CANCELLED')
            ->selectRaw('project_id, state, COUNT(*) AS n')->groupBy('project_id', 'state')->toBase()->get();
        foreach ($grouped as $row) {
            $counts[$row->project_id][$row->state] = (int) $row->n;
        }

        $rows = [];
        foreach ($projects as $project) {
            $byState = $counts[$project->id] ?? [];
            $total = array_sum($byState);
            $done = ($byState['APPROVED'] ?? 0) + ($byState['COMPLETED'] ?? 0);
            $rows[] = [
                'code' => $project->code,
                'name' => $project->name,
                'manager' => $this->label($project->manager_id),
                'state' => $project->state,
                'tasks' => $total,
                'done' => $done,
                'pct' => $total > 0 ? (int) round($done / $total * 100) : null,
                'pendingReviews' => $byState['SUBMITTED'] ?? 0,
                'plannedEnd' => $project->planned_end?->toDateString(),
            ];
        }

        return [$columns, $rows];
    }

    private function outputAccepted(): array
    {
        $columns = [self::col('employee', 'Employee'), self::col('tasks', 'Accepted tasks', true), self::col('points', 'Accepted points', true), self::col('avgQuality', 'Avg quality', true)];
        $this->notes[] = 'Output is counted once per accepted task baseline; uploads and revision counts are not output.';

        // One active credit per task baseline is the unit of accepted output (section 7).
        $credits = $this->inPeriod(ApprovalCredit::query(), 'credited_at')->whereNull('reversed_at')->whereNull('reversal_of')
            ->whereIn('credited_employee_id', $this->scopeIds())->get();
        if ($this->f['project'] !== null) {
            $inProject = Task::query()->whereIn('id', $credits->pluck('task_id'))->where('project_id', $this->f['project'])->pluck('id')->flip();
            $credits = $credits->filter(static fn (ApprovalCredit $c) => isset($inProject[$c->task_id]));
        }
        $quality = ReviewDecision::query()->whereIn('submission_id', $credits->pluck('submission_id'))->pluck('weighted_quality', 'submission_id');
        $byEmployee = $credits->groupBy('credited_employee_id');

        $rows = [];
        foreach ($this->emps as $employee) {
            $mine = $byEmployee->get($employee->id, collect());
            if ($mine->isEmpty() && $this->f['employee'] === null) {
                continue;
            }
            $scores = $mine->map(static fn (ApprovalCredit $c) => $quality[$c->submission_id] ?? null)->filter(static fn ($q) => $q !== null);
            $rows[] = [
                'employee' => $employee->display_name,
                'tasks' => $mine->count(),
                'points' => self::num($mine->sum(static fn (ApprovalCredit $c) => (float) $c->points)),
                'avgQuality' => $scores->isEmpty() ? null : self::num($scores->avg(static fn ($q) => (float) $q)),
            ];
        }

        return [$columns, $rows];
    }

    private function reviewTurnaround(): array
    {
        $columns = [self::col('reviewer', 'Reviewer'), self::col('decisions', 'Decisions', true), self::col('approvals', 'Approvals', true),
            self::col('revisions', 'Revisions requested', true), self::col('avgHours', 'Avg hours to decision', true), self::col('pending', 'Pending now', true)];

        $projectTasks = $this->f['project'] !== null ? Task::query()->where('project_id', $this->f['project'])->pluck('id')->flip() : null;
        $pendingQuery = Task::query()->where('state', 'SUBMITTED')->whereNotNull('reviewer_id')
            ->when($this->f['project'] !== null, fn (Builder $q) => $q->where('project_id', $this->f['project']));
        $pending = $pendingQuery->selectRaw('reviewer_id, COUNT(*) AS n')->groupBy('reviewer_id')->toBase()->pluck('n', 'reviewer_id');

        $decisions = $this->inPeriod(ReviewDecision::query(), 'decided_at')->get()
            ->filter(static fn (ReviewDecision $d) => $projectTasks === null || isset($projectTasks[$d->task_id]));
        $submittedAt = Submission::query()->whereIn('id', $decisions->pluck('submission_id'))->get(['id', 'submitted_at'])->keyBy('id');
        $byReviewer = $decisions->groupBy('reviewer_id');

        $reviewers = ReviewDecision::query()->distinct()->pluck('reviewer_id')->merge($pending->keys())->unique()
            ->filter(fn ($id) => $this->inScope($id))
            ->sortBy(fn ($id) => $this->label($id))->values();

        $rows = [];
        foreach ($reviewers as $reviewerId) {
            $mine = $byReviewer->get($reviewerId, collect());
            $seconds = $mine->map(static function (ReviewDecision $d) use ($submittedAt): int {
                $submitted = $submittedAt->get($d->submission_id)?->submitted_at;

                return $submitted === null ? 0 : max(0, $d->decided_at->getTimestamp() - $submitted->getTimestamp());
            });
            $rows[] = [
                'reviewer' => $this->label($reviewerId),
                'decisions' => $mine->count(),
                'approvals' => $mine->where('decision', 'APPROVE')->count(),
                'revisions' => $mine->where('decision', 'REQUEST_REVISION')->count(),
                'avgHours' => $seconds->isEmpty() ? null : self::num($seconds->avg() / 3600, 1),
                'pending' => (int) ($pending[$reviewerId] ?? 0),
            ];
        }

        return [$columns, $rows];
    }

    private function revisionReasons(): array
    {
        $columns = [self::col('date', 'Date'), self::col('task', 'Task'), self::col('employee', 'Assignee'), self::col('reviewer', 'Reviewer'),
            self::col('failed', 'Failed checklist items'), self::col('feedback', 'Feedback')];
        $this->notes[] = 'Revision counts are diagnostic and are not an automatic pay penalty.';

        $reviews = $this->inPeriod(ReviewDecision::query(), 'decided_at')->where('decision', 'REQUEST_REVISION')
            ->orderByDesc('decided_at')->orderByDesc('id')->get();
        $tasks = Task::query()->whereIn('id', $reviews->pluck('task_id'))->get()->keyBy('id');

        $rows = [];
        foreach ($reviews as $review) {
            $task = $tasks->get($review->task_id);
            if ($task === null || ! $this->inScope($task->assignee_id) || ($this->f['project'] !== null && $task->project_id !== $this->f['project'])) {
                continue;
            }
            $labels = collect($task->acceptance_checklist ?? [])->pluck('label', 'id');
            $failed = [];
            foreach (($review->checklist ?? []) as $itemId => $met) {
                if (! $met) {
                    $failed[] = $labels[$itemId] ?? $itemId;
                }
            }
            $rows[] = [
                'date' => $this->date($review->decided_at),
                'task' => $task->title,
                'employee' => $this->label($task->assignee_id),
                'reviewer' => $this->label($review->reviewer_id),
                'failed' => implode('; ', $failed),
                'feedback' => (string) ($review->feedback ?? ''),
            ];
        }

        return [$columns, $rows];
    }

    private function workload(): array
    {
        $columns = [self::col('employee', 'Employee'), self::col('team', 'Team'), self::col('open', 'Open tasks', true), self::col('points', 'Open points', true),
            self::col('estimateHours', 'Estimated hours', true), self::col('overdue', 'Overdue', true), self::col('blocked', 'Blocked', true)];

        $active = $this->emps->where('employment_status', 'ACTIVE');
        $tasks = Task::query()->whereIn('assignee_id', $active->pluck('id'))->whereIn('state', self::OPEN_WORK)
            ->when($this->f['project'] !== null, fn (Builder $q) => $q->where('project_id', $this->f['project']))
            ->get(['id', 'assignee_id', 'state', 'baseline_points', 'estimate_minutes', 'due_at'])->groupBy('assignee_id');
        $teams = Team::withTrashed()->pluck('name', 'id');

        $rows = [];
        foreach ($active as $employee) {
            $mine = $tasks->get($employee->id, collect());
            $rows[] = [
                'employee' => $employee->display_name,
                'team' => $teams[$employee->team_id] ?? '—',
                'open' => $mine->count(),
                'points' => self::num($mine->sum(static fn (Task $t) => (float) $t->baseline_points)),
                'estimateHours' => self::num($mine->sum(static fn (Task $t) => (int) ($t->estimate_minutes ?? 0)) / 60, 1),
                'overdue' => $mine->filter(fn (Task $t) => $t->due_at->lt($this->now) && $t->state !== 'SUBMITTED')->count(),
                'blocked' => $mine->where('state', 'BLOCKED')->count(),
            ];
        }

        return [$columns, $rows];
    }

    /* ------------------------------------------------------------ workforce */

    private function attendanceSummary(): array
    {
        $columns = [self::col('employee', 'Employee'), self::col('scheduled', 'Scheduled days', true), self::col('present', 'Present', true), self::col('late', 'Late', true),
            self::col('incomplete', 'Incomplete', true), self::col('leave', 'Leave', true), self::col('holiday', 'Holiday', true), self::col('absent', 'Absent / unknown', true)];
        $this->notes[] = 'Absent/unknown means no check-in evidence; it is reviewed by a person, not assumed to be unpaid.';

        $active = $this->emps->where('employment_status', 'ACTIVE');
        // Materialized daily summaries; the attendance events remain the authoritative source (section 16).
        $days = DailyAttendance::query()->whereIn('employee_id', $active->pluck('id'))
            ->whereDate('business_date', '>=', $this->f['from'])->whereDate('business_date', '<=', min($this->f['to'], $this->today))
            ->get(['id', 'employee_id', 'business_date', 'status', 'flags', 'check_in'])->groupBy('employee_id');

        $rows = [];
        foreach ($active as $employee) {
            $r = ['scheduled' => 0, 'present' => 0, 'late' => 0, 'incomplete' => 0, 'leave' => 0, 'holiday' => 0, 'absent' => 0];
            foreach ($days->get($employee->id, collect()) as $day) {
                if ($day->status === 'OFF') {
                    continue;
                }
                $r['scheduled']++;
                $flags = implode(' | ', array_map('strval', $day->flags ?? []));
                switch ($day->status) {
                    case 'HOLIDAY':
                        $r['holiday']++;
                        break;
                    case 'LEAVE':
                        $r['leave']++;
                        break;
                    case 'PRESENT':
                    case 'LATE':
                    case 'INCOMPLETE':
                        $r['present']++;
                        if ($day->status === 'LATE' || stripos($flags, 'Late by') !== false) {
                            $r['late']++;
                        }
                        if ($day->status === 'INCOMPLETE' || stripos($flags, 'Missing checkout') !== false) {
                            $r['incomplete']++;
                        }
                        break;
                    default: // ABSENT, UNKNOWN
                        $r['absent']++;
                }
            }
            $rows[] = ['employee' => $employee->display_name] + $r;
        }

        return [$columns, $rows];
    }

    private function leaveLedger(): array
    {
        $columns = [self::col('employee', 'Employee'), self::col('type', 'Leave type'), self::col('entitlement', 'Entitlement + carryover (days)', true),
            self::col('used', 'Used (days)', true), self::col('reserved', 'Reserved (days)', true), self::col('balance', 'Balance (days)', true)];

        $entries = LeaveLedgerEntry::query()->whereIn('employee_id', $this->scopeIds())
            ->get(['id', 'employee_id', 'type_id', 'delta_minutes', 'entry_type', 'reversal_of']);
        $kindById = $entries->pluck('entry_type', 'id');
        $types = LeaveType::query()->orderBy('name')->orderBy('id')->get();
        $grouped = $entries->groupBy(static fn (LeaveLedgerEntry $e) => $e->employee_id.'|'.$e->type_id);

        $rows = [];
        foreach ($this->emps as $employee) {
            foreach ($types as $type) {
                $mine = $grouped->get($employee->id.'|'.$type->id);
                if ($mine === null) {
                    continue;
                }
                $minutes = ['entitlement' => 0, 'used' => 0, 'reserved' => 0];
                foreach ($mine as $entry) {
                    // A reversal is netted against the kind of entry it reverses, so the balance stays the sum of deltas.
                    $kind = $entry->entry_type === 'REVERSAL' ? ($kindById[$entry->reversal_of] ?? 'ADJUSTMENT') : $entry->entry_type;
                    $bucket = match ($kind) {
                        'USE' => 'used',
                        'RESERVE' => 'reserved',
                        default => 'entitlement',
                    };
                    $minutes[$bucket] += $entry->delta_minutes;
                }
                $entitlement = $minutes['entitlement'] / 480;
                $used = -$minutes['used'] / 480;
                $reserved = -$minutes['reserved'] / 480;
                $rows[] = [
                    'employee' => $employee->display_name,
                    'type' => $type->name,
                    'entitlement' => self::num($entitlement),
                    'used' => self::num($used),
                    'reserved' => self::num($reserved),
                    'balance' => self::num($entitlement - $used - $reserved),
                ];
            }
        }

        return [$columns, $rows];
    }

    private function overtimeVsActual(): array
    {
        $columns = [self::col('date', 'Date'), self::col('employee', 'Employee'), self::col('task', 'Task'), self::col('requested', 'Requested min', true),
            self::col('actual', 'Actual min', true), self::col('approved', 'Approved min', true), self::col('status', 'Status'), self::col('unscheduled', 'Unscheduled')];
        $this->notes[] = 'Unscheduled overtime is flagged for human review; it is never automatically declared unpaid.';

        $query = OvertimeRequest::query()->whereDate('date', '>=', $this->f['from'])->whereDate('date', '<=', $this->f['to'])
            ->when($this->f['status'] !== null, fn (Builder $q) => $q->where('status', $this->f['status']));
        if (! $this->org || $this->filtered) {
            $query->whereIn('employee_id', $this->scopeIds());
        }
        $requests = $query->orderByDesc('date')->orderBy('id')->get();
        $tasks = Task::query()->whereIn('id', $requests->pluck('task_id')->filter())->get(['id', 'title', 'project_id'])->keyBy('id');

        $rows = [];
        foreach ($requests as $request) {
            $task = $request->task_id !== null ? $tasks->get($request->task_id) : null;
            if ($this->f['project'] !== null && $task?->project_id !== $this->f['project']) {
                continue;
            }
            $rows[] = [
                'date' => $request->date?->toDateString(),
                'employee' => $this->label($request->employee_id),
                'task' => $task?->title ?? '—',
                'requested' => (int) $request->requested_minutes,
                'actual' => $request->actual_minutes,
                'approved' => $request->approved_minutes,
                'status' => $request->status,
                'unscheduled' => $request->unscheduled ? 'Yes' : 'No',
            ];
        }

        return [$columns, $rows];
    }

    /* ------------------------------------------------------------ tracking, performance, payroll */

    private function monitoringCoverage(): array
    {
        Authz::require('monitoring.summary.read', 'Monitoring summaries require monitoring access.');
        $columns = [self::col('date', 'Date'), self::col('employee', 'Employee'), self::col('device', 'Device'), self::col('active', 'Active min', true),
            self::col('idle', 'Idle min', true), self::col('paused', 'Paused min', true), self::col('unknown', 'Unknown min', true), self::col('gaps', 'Gaps', true),
            self::col('coverage', 'Known coverage %', true)];
        $this->notes[] = 'Gaps are shown as unknown coverage, never as worked or idle time. No screenshots or URLs appear in reports.';

        $query = $this->inPeriod(TrackingSession::query(), 'started_at');
        if (! $this->org || $this->filtered) {
            $query->whereIn('employee_id', $this->scopeIds());
        }
        Authz::scopeToEmployees($query, 'monitoring.summary.read');
        $sessions = $query->orderByDesc('started_at')->orderBy('id')->get();
        $gaps = CoverageGap::query()->whereIn('session_id', $sessions->pluck('id'))->selectRaw('session_id, COUNT(*) AS n')->groupBy('session_id')->toBase()->pluck('n', 'session_id');
        $devices = Device::query()->pluck('hostname', 'id');

        $rows = [];
        foreach ($sessions as $session) {
            $total = $session->active_minutes + $session->idle_minutes + $session->paused_minutes + $session->unknown_minutes;
            $rows[] = [
                'date' => $this->date($session->started_at),
                'employee' => $this->label($session->employee_id),
                'device' => $devices[$session->device_id] ?? '—',
                'active' => $session->active_minutes,
                'idle' => $session->idle_minutes,
                'paused' => $session->paused_minutes,
                'unknown' => $session->unknown_minutes,
                'gaps' => (int) ($gaps[$session->id] ?? 0),
                'coverage' => $total > 0 ? self::num(($total - $session->unknown_minutes) / $total * 100, 1) : null,
            ];
        }

        return [$columns, $rows];
    }

    private function scoreComponents(): array
    {
        Authz::require('score.read', 'Score reports require score access.');
        $columns = [self::col('employee', 'Employee'), self::col('period', 'Period'), self::col('A', 'A', true), self::col('O', 'O', true), self::col('Q', 'Q', true),
            self::col('D', 'D', true), self::col('L', 'L', true), self::col('coverage', 'Coverage', true), self::col('score', 'Score', true), self::col('status', 'Status')];
        $this->notes[] = "Scores support coaching and review; they don't calculate wages or trigger penalties. Coverage below 100% is not a full comparable score.";

        $query = ScoreSnapshot::query()->whereDate('period_end', '>=', $this->f['from'])->whereDate('period_start', '<=', $this->f['to'])
            ->when($this->f['status'] !== null, fn (Builder $q) => $q->where('status', $this->f['status']));
        if (! $this->org || $this->filtered) {
            $query->whereIn('employee_id', $this->scopeIds());
        }
        Authz::scopeToEmployees($query, 'score.read');
        $snapshots = $query->get()->sortBy(fn (ScoreSnapshot $s) => [-strtotime((string) $s->period_start), $this->label($s->employee_id)])->values();

        $rows = [];
        foreach ($snapshots as $snapshot) {
            $values = [];
            foreach ($snapshot->components ?? [] as $component) {
                $values[$component['key'] ?? ''] = $component['value'] ?? null;
            }
            $row = ['employee' => $this->label($snapshot->employee_id), 'period' => $snapshot->period_start?->toDateString().' – '.$snapshot->period_end?->toDateString()];
            foreach (['A', 'O', 'Q', 'D', 'L'] as $key) {
                $row[$key] = isset($values[$key]) ? self::num($values[$key]) : 'N/A';
            }
            $row['coverage'] = ((int) round(((float) $snapshot->coverage_weight) * 100)).'%';
            $row['score'] = self::num($snapshot->override['score'] ?? $snapshot->weighted_score, 1);
            $row['status'] = $snapshot->status;
            $rows[] = $row;
        }

        return [$columns, $rows];
    }

    private function payrollRegister(): array
    {
        $columns = [self::col('period', 'Period'), self::col('run', 'Run'), self::col('state', 'State'), self::col('employee', 'Employee'), self::col('gross', 'Gross', true),
            self::col('deductions', 'Deductions', true), self::col('net', 'Net', true), self::col('adjustments', 'Approved adjustments')];
        $this->notes[] = 'Payroll exports never initiate bank transfers. Access is logged.';

        $periods = PayrollPeriod::query()->whereDate('end_date', '>=', $this->f['from'])->whereDate('start_date', '<=', $this->f['to'])->get()->keyBy('id');
        $runs = PayrollRun::query()->whereIn('period_id', $periods->keys())
            ->when($this->f['status'] !== null, fn (Builder $q) => $q->where('state', $this->f['status']))->get()
            ->sortBy(static fn (PayrollRun $r) => [-strtotime((string) $periods[$r->period_id]->start_date), -$r->revision])->values();
        $lineQuery = PayrollLine::query()->whereIn('run_id', $runs->pluck('id'));
        if ($this->filtered) {
            $lineQuery->whereIn('employee_id', $this->scopeIds());
        }
        $lines = $lineQuery->get()->filter(fn (PayrollLine $l) => $this->inScope($l->employee_id))->groupBy('run_id');
        $adjustments = PayComponent::query()->whereIn('line_id', $lines->flatten(1)->pluck('id'))->where('status', 'APPROVED')->where('category', '!=', 'BASE')
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('line_id');

        $rows = [];
        foreach ($runs as $run) {
            $period = $periods[$run->period_id];
            $mine = $lines->get($run->id, collect())->sortBy(fn (PayrollLine $l) => $this->label($l->employee_id));
            foreach ($mine as $line) {
                $approved = $adjustments->get($line->id, collect())->map(static fn (PayComponent $c) => $c->category.': '.$c->amount)->implode('; ');
                $rows[] = [
                    'period' => $period->label,
                    'run' => 'r'.$run->revision,
                    'state' => $run->state,
                    'employee' => $this->label($line->employee_id),
                    'gross' => (string) $line->gross,
                    'deductions' => (string) $line->deductions,
                    'net' => (string) $line->net,
                    'adjustments' => $approved !== '' ? $approved : '—',
                ];
            }
        }

        return [$columns, $rows];
    }

    /* ------------------------------------------------------------ people & platform */

    private function assetCustody(): array
    {
        $columns = [self::col('tag', 'Asset tag'), self::col('model', 'Model'), self::col('type', 'Type'), self::col('state', 'State'), self::col('custodian', 'Custodian'),
            self::col('issued', 'Issued'), self::col('acknowledged', 'Acknowledged')];

        $query = Asset::query()->when($this->f['status'] !== null, fn (Builder $q) => $q->where('state', $this->f['status']));
        if (! $this->org || $this->filtered) {
            // Outside organization scope only assets held by people in scope are listed.
            $query->whereIn('assigned_employee_id', $this->scopeIds());
        }
        $assets = $query->orderBy('asset_tag')->get();
        $open = AssetAssignment::query()->whereIn('asset_id', $assets->pluck('id'))->whereNull('returned_at')->get()->keyBy('asset_id');

        $rows = [];
        foreach ($assets as $asset) {
            $assignment = $open->get($asset->id);
            $rows[] = [
                'tag' => $asset->asset_tag,
                'model' => $asset->model,
                'type' => $asset->type,
                'state' => $asset->state,
                'custodian' => $this->label($asset->assigned_employee_id),
                'issued' => $assignment !== null ? $this->date($assignment->issued_at) : '—',
                'acknowledged' => $assignment !== null ? ($assignment->acknowledged_at !== null ? 'Yes' : 'No') : '—',
            ];
        }

        return [$columns, $rows];
    }

    private function storageUtilization(): array
    {
        if (! $this->org) {
            Api::forbidden('Storage utilization is an organization-level report.');
        }
        $columns = [self::col('category', 'Category'), self::col('gb', 'GiB', true), self::col('pct', '% of pool', true), self::col('files', 'Tracked files', true)];

        $health = MediaHealth::dto();
        $usage = MediaHealth::usageByCategory();
        $rows = [];
        foreach ($health['byCategory'] as $category) {
            $rows[] = [
                'category' => $category['category'],
                'gb' => self::num($category['bytes'] / self::GB, 1),
                'pct' => self::num($category['bytes'] / $health['poolBytes'] * 100, 1),
                'files' => $usage[$category['category']]['files'] ?? 0,
            ];
        }
        $tb = $health['poolBytes'] / (1024 ** 4);
        $pool = $tb >= 1 ? self::num($tb, 2).' TB' : self::num($health['poolBytes'] / self::GB, 1).' GB';
        $this->notes[] = "Pool: $pool. Used {$health['usedPct']}%. Alerts at 70%, 85% and 95%.";

        return [$columns, $rows];
    }
}
