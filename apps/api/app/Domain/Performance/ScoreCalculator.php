<?php

namespace App\Domain\Performance;

use App\Models\ApprovalCredit;
use App\Models\DailyAttendance;
use App\Models\PolicyVersion;
use App\Models\ReviewDecision;
use App\Models\Submission;
use App\Models\Task;
use App\Models\TaskBaselineRevision;
use App\Models\WorkLog;
use App\Support\Ctx;
use App\Support\Score;
use App\Support\Tz;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Productivity score inputs (specification section 13): P = 0.25A + 0.30O + 0.20Q + 0.15D + 0.10L.
 *
 * Pure read model: it reads attendance summaries, task baselines, approval credits, review decisions,
 * submissions and work logs and returns the five components with their numerators, denominators and
 * sources. It never writes, and nothing it returns creates or changes pay — scores support coaching
 * and review only.
 *
 * Rules worth knowing before changing anything here:
 *  - A component without a valid denominator is N/A (value null) and is excluded from coverage; the
 *    weighted score is then normalized over the applicable weights and is not the full comparable score.
 *  - Output is counted once per task baseline, from the active (non-reversed) approval credit only.
 *    Uploads, submission versions and revision counts are never output.
 *  - The commitment (who, how many points, due when) is the agreed baseline, which only changes
 *    through a TaskBaselineRevision. A cancelled task stays committed unless its credit disposition
 *    removed it from the commitment.
 *  - Days and tasks that are not over yet (today's attendance, work not yet due) are not counted.
 */
final class ScoreCalculator
{
    public const EXPLAIN = [
        'A' => 'Credited eligible presence minutes over eligible scheduled minutes, excluding approved leave and holidays.',
        'O' => 'Accepted baseline output points over committed points.',
        'Q' => 'Points-weighted average rubric score of accepted work.',
        'D' => 'On-time accepted points over all due points.',
        'L' => 'Accepted reconciled logged minutes over submitted logged minutes, per day, weighted by eligible scheduled minutes.',
    ];

    public const NOT_APPLICABLE = [
        'A' => 'No eligible scheduled minutes in this period.',
        'O' => 'No committed output points in this period.',
        'Q' => 'No accepted tasks with output points.',
        'D' => 'No output points were due.',
        'L' => 'No required or reviewed work logs in this period.',
    ];

    /** Cancellation disposition that takes a task out of the committed points (a baseline revision). */
    public const REMOVED_FROM_COMMITMENT = 'REMOVE_FROM_COMMITMENT';

    /**
     * @param  string  $periodStart  business date (YYYY-MM-DD) in the organization timezone, inclusive
     * @param  string  $periodEnd  business date, inclusive
     * @return array{
     *   employeeId:string, periodStart:string, periodEnd:string,
     *   components:list<array{key:string,label:string,weight:float,numerator:int|float|null,denominator:int|float|null,value:?float,provisional:bool,explanation:string,sources:list<array{type:string,id:string,label:string}>}>,
     *   coverageWeight:float, weightedScore:?float, comparable:bool, provisional:bool,
     *   formulaVersion:int, policyVersion:int,
     *   evidence:list<array{component:string,numerator:?float,denominator:?float,sourceType:string,sourceId:?string,sourceVersion:?int,label:?string}>
     * }
     */
    public function compute(string $employeeId, string $periodStart, string $periodEnd): array
    {
        $tz = Ctx::timezone();
        $today = Tz::today($tz);
        $from = Tz::zonedToUtc($periodStart, '00:00', $tz);
        $to = Tz::zonedToUtc(Tz::addDays($periodEnd, 1), '00:00', $tz);
        // While the period is still running every component can still move.
        $open = $periodEnd >= $today;
        // Work that is not due yet is not committed "to date".
        $cutoff = $to->greaterThan(now()) ? now() : $to;

        $attendance = DailyAttendance::query()
            ->where('employee_id', $employeeId)
            ->whereDate('business_date', '>=', $periodStart)
            ->whereDate('business_date', '<=', $periodEnd)
            ->orderBy('business_date')
            ->get();

        $work = $this->work($employeeId, $from, $cutoff);

        $parts = [
            'A' => $this->attendance($attendance, $today),
            'O' => $this->output($work),
            'Q' => $this->quality($work),
            'D' => $this->deadlines($work),
            'L' => $this->workLogs($employeeId, $attendance, $periodStart, $periodEnd, $today),
        ];

        $components = [];
        $values = [];
        $evidence = [];
        foreach ($parts as $key => $part) {
            $value = $part['value'];
            $values[$key] = $value;
            $components[] = [
                'key' => $key,
                'label' => Score::LABELS[$key],
                'weight' => Score::WEIGHTS[$key] / 100,
                'numerator' => $value === null ? null : self::number($part['numerator']),
                'denominator' => $value === null ? null : self::number($part['denominator']),
                'value' => $value,
                'provisional' => $open || $part['provisional'],
                'explanation' => trim(($value === null ? self::NOT_APPLICABLE[$key] : self::EXPLAIN[$key]).' '.implode(' ', $part['notes'])),
                'sources' => $part['sources'],
            ];
            foreach ($part['evidence'] as $row) {
                $evidence[] = ['component' => $key] + $row;
            }
        }

        $result = Score::productivity($values);

        return [
            'employeeId' => $employeeId,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'components' => $components,
            'coverageWeight' => (float) $result['coverageWeight'],
            'weightedScore' => $result['score'],
            'comparable' => $result['comparable'],
            'provisional' => $open || collect($parts)->contains(fn (array $p) => $p['provisional']),
            'formulaVersion' => Score::FORMULA_VERSION,
            'policyVersion' => (int) (PolicyVersion::approved('SCORING')?->version ?? 1),
            'evidence' => $evidence,
        ];
    }

    /* ------------------------------------------------------------------ A: attendance */

    /**
     * A = 100 x min(credited eligible presence minutes / eligible scheduled minutes, 1).
     * `scheduled_minutes` already excludes approved leave and holidays. Presence is capped at the
     * day's eligible minutes, so overtime can never lift the component above 100 or hide an absence.
     */
    private function attendance(Collection $rows, string $today): array
    {
        $credited = 0;
        $scheduled = 0;
        $incomplete = 0;
        $sources = [];
        $evidence = [];
        foreach ($rows as $row) {
            $date = $row->business_date->toDateString();
            $eligible = (int) $row->scheduled_minutes;
            if ($date >= $today || $eligible <= 0) {
                continue; // the day is not over, or nothing was scheduled (off day, leave, holiday)
            }
            $present = max(0, min((int) $row->credited_minutes, $eligible));
            $isIncomplete = (bool) $row->provisional || in_array($row->status, ['INCOMPLETE', 'UNKNOWN'], true);
            $credited += $present;
            $scheduled += $eligible;
            $incomplete += $isIncomplete ? 1 : 0;
            $evidence[] = self::evidence($present, $eligible, 'daily_attendance', $row->id, null, $date);
            if ($isIncomplete || $present < $eligible) {
                $sources[] = ['type' => 'daily_attendance', 'id' => $row->id, 'label' => "$date: $present / $eligible min".($isIncomplete ? ' (incomplete)' : '')];
            }
        }

        return [
            'value' => Score::ratio100($credited, $scheduled),
            'numerator' => $credited,
            'denominator' => $scheduled,
            'provisional' => $incomplete > 0,
            'notes' => $incomplete > 0 ? ["$incomplete incomplete day(s) are provisional until reviewed."] : [],
            'sources' => $sources,
            'evidence' => $evidence,
        ];
    }

    /* ------------------------------------------------------------------ committed work (O, Q, D) */

    /**
     * The employee's committed tasks whose agreed baseline due instant falls in [$from, $cutoff),
     * each with its accepted output (active approval credit), approving decision and approved
     * submission version. A task without a due date has no dated commitment: it counts in the period
     * its output was approved (its active credit falls in [$from, $cutoff)) for output and quality,
     * and is never on time or late, so it stays out of the deadline component.
     *
     * @return list<array<string,mixed>>
     */
    private function work(string $employeeId, Carbon $from, Carbon $cutoff): array
    {
        // Tasks whose commitment a baseline revision gave to this employee (whoever is assigned now).
        $viaRevision = TaskBaselineRevision::query()->where('assignee_after', $employeeId)->pluck('task_id')->unique()->values()->all();

        // Undated tasks whose output was credited to this employee within the period.
        $undatedCredited = ApprovalCredit::query()->where('credited_employee_id', $employeeId)
            ->where('credited_at', '>=', $from)->where('credited_at', '<', $cutoff)
            ->pluck('task_id')->unique()->values()->all();

        $tasks = Task::query()
            ->where('state', '!=', 'DRAFT') // a draft is not a commitment yet
            ->where(function ($q) use ($from, $cutoff, $undatedCredited) {
                $q->where(fn ($d) => $d->where('baseline_due_at', '>=', $from)->where('baseline_due_at', '<', $cutoff));
                if ($undatedCredited !== []) {
                    $q->orWhere(fn ($u) => $u->whereNull('baseline_due_at')->whereIn('id', $undatedCredited));
                }
            })
            ->where(function ($q) use ($employeeId, $viaRevision) {
                $q->where('assignee_id', $employeeId);
                if ($viaRevision !== []) {
                    $q->orWhereIn('id', $viaRevision);
                }
            })
            ->get();
        if ($tasks->isEmpty()) {
            return [];
        }

        $revisions = TaskBaselineRevision::query()->whereIn('task_id', $tasks->pluck('id'))
            ->orderBy('baseline_version')->orderBy('effective_at')->orderBy('created_at')->get()->groupBy('task_id');

        $committed = [];
        foreach ($tasks as $task) {
            $baseline = $this->baseline($task, $revisions->get($task->id, collect()));
            if ($baseline['holder'] !== $employeeId || $baseline['points'] <= 0) {
                continue; // someone else's commitment, or zero points (cannot skew any ratio)
            }
            if ($task->state === 'CANCELLED' && $task->credit_disposition === self::REMOVED_FROM_COMMITMENT) {
                continue; // the manager removed it from the commitment when cancelling
            }
            $committed[$task->id] = ['task' => $task] + $baseline;
        }
        if ($committed === []) {
            return [];
        }

        $ids = array_keys($committed);
        $credits = ApprovalCredit::query()->whereIn('task_id', $ids)->where('credited_employee_id', $employeeId)
            ->orderBy('baseline_version')->orderBy('credited_at')->get()->groupBy('task_id');
        $approvals = ReviewDecision::query()->whereIn('task_id', $ids)->where('decision', 'APPROVE')->get();
        $approvalBySubmission = $approvals->keyBy('submission_id');
        $approvedTaskIds = $approvals->pluck('task_id')->flip();

        $active = [];
        foreach ($ids as $id) {
            $active[$id] = $this->activeCredit($credits->get($id, collect()), (int) $committed[$id]['task']->baseline_version);
        }
        $submissions = Submission::query()->whereIn('id', collect($active)->filter()->pluck('submission_id')->all())->get()->keyBy('id');

        $rows = [];
        foreach ($committed as $id => $c) {
            /** @var Task $task */
            $task = $c['task'];
            $credit = $active[$id];
            $cancelled = $task->state === 'CANCELLED';
            $submission = $credit ? $submissions->get($credit->submission_id) : null;
            $decision = $credit ? $approvalBySubmission->get($credit->submission_id) : null;
            $submittedAt = $submission?->submitted_at ?? $submission?->frozen_at;
            $undated = $c['due'] === null;
            if ($undated && ($credit === null || $credit->credited_at < $from || $credit->credited_at >= $cutoff)) {
                continue; // undated work belongs to the period of its (still active) approval only
            }
            $rows[] = [
                'task' => $task,
                'points' => $c['points'],
                'due' => $c['due'],
                'cancelled' => $cancelled,
                'credit' => $credit,
                // Output counts once per task baseline and never exceeds the committed points.
                'accepted' => $credit ? max(0.0, min((float) $credit->points, $c['points'])) : 0.0,
                'decision' => $decision,
                'submission' => $submission,
                // Reviewer delay never penalizes: only the approved version's submission time matters.
                'onTime' => ! $undated && $credit !== null && $submittedAt !== null && $submittedAt->lessThanOrEqualTo($c['due']),
                // No due date: counts for output and quality, never for deadlines.
                'undated' => $undated,
                'sortAt' => $undated ? $credit->credited_at : $c['due'],
                // Acceptance existed and was invalidated (reopen): provisional until re-approved.
                'reopened' => $credit === null && ! $cancelled && ($credits->get($id, collect())->isNotEmpty() || $approvedTaskIds->has($id)),
            ];
        }
        usort($rows, static fn (array $a, array $b) => [$a['sortAt']->getTimestamp(), $a['task']->id] <=> [$b['sortAt']->getTimestamp(), $b['task']->id]);

        return $rows;
    }

    /**
     * The agreed baseline. Points and the due instant are the task's baseline fields: the work
     * domain changes them only together with a TaskBaselineRevision (an operational deadline change
     * is recorded too, but leaves `baseline_due_at` — and therefore the score — alone). The
     * commitment holder is the assignee of the latest revision that records a reassignment, so a
     * commitment never moves to another person without a baseline revision; a task that was never
     * reassigned belongs to its assignee.
     *
     * @return array{holder:?string,points:float,due:?Carbon}
     */
    private function baseline(Task $task, Collection $revisions): array
    {
        $holder = $task->assignee_id;
        foreach ($revisions as $r) {
            if ($r->assignee_after !== null && $r->assignee_after !== $r->assignee_before) {
                $holder = $r->assignee_after;
            }
        }

        return ['holder' => $holder, 'points' => (float) $task->baseline_points, 'due' => $task->baseline_due_at];
    }

    /** The single non-reversed credit of a task, preferring the current baseline version. */
    private function activeCredit(Collection $credits, int $baselineVersion): ?ApprovalCredit
    {
        $reversedIds = $credits->pluck('reversal_of')->filter()->flip();
        $active = $credits->filter(fn (ApprovalCredit $c) => $c->reversed_at === null && $c->reversal_of === null && ! $reversedIds->has($c->id));

        return $active->firstWhere('baseline_version', $baselineVersion) ?? $active->last();
    }

    /** O = 100 x min(accepted baseline output points / committed output points, 1). */
    private function output(array $work): array
    {
        $accepted = 0.0;
        $committed = 0.0;
        $pending = 0;
        $sources = [];
        $evidence = [];
        foreach ($work as $w) {
            $accepted += $w['accepted'];
            $committed += $w['points'];
            $pending += (! $w['credit'] && ! $w['cancelled']) ? 1 : 0;
            $state = match (true) {
                $w['credit'] !== null => $w['accepted'] < $w['points'] ? ', '.self::points($w['accepted']).' accepted' : '',
                $w['cancelled'] => ', cancelled without credit',
                $w['reopened'] => ', reopened',
                default => ', not accepted yet',
            };
            $sources[] = ['type' => 'task', 'id' => $w['task']->id, 'label' => $w['task']->title.' ('.self::points($w['points']).' pts'.$state.')'];
            $evidence[] = self::evidence($w['accepted'], $w['points'], 'task', $w['task']->id, (int) $w['task']->baseline_version, $w['task']->title);
        }

        return [
            'value' => Score::ratio100($accepted, $committed),
            'numerator' => $accepted,
            'denominator' => $committed,
            'provisional' => $pending > 0,
            'notes' => $pending > 0 ? ["$pending committed task(s) have no accepted output yet."] : [],
            'sources' => $sources,
            'evidence' => $evidence,
        ];
    }

    /** Q = sum(accepted points x rubric score) / sum(accepted points), from the exact approving decision. */
    private function quality(array $work): array
    {
        $scored = [];
        $numerator = 0.0;
        $denominator = 0.0;
        $unscored = 0;
        $reopened = 0;
        $sources = [];
        $evidence = [];
        foreach ($work as $w) {
            $reopened += $w['reopened'] ? 1 : 0;
            if ($w['credit'] === null || $w['accepted'] <= 0) {
                continue;
            }
            $quality = $w['decision']?->weighted_quality;
            if ($quality === null) {
                $unscored++;

                continue;
            }
            $scored[] = ['points' => $w['accepted'], 'quality' => $quality];
            $numerator += $w['accepted'] * (float) $quality;
            $denominator += $w['accepted'];
            $sources[] = ['type' => 'task', 'id' => $w['task']->id, 'label' => $w['task']->title.' ('.self::points($w['accepted']).' pts x '.self::points((float) $quality).')'];
            $evidence[] = self::evidence($w['accepted'] * (float) $quality, $w['accepted'], 'review_decision', $w['decision']->id, (int) $w['decision']->rubric_version, $w['task']->title);
        }

        $notes = [];
        if ($reopened > 0) {
            $notes[] = "$reopened reopened task(s) are excluded and provisional until re-approved.";
        }
        if ($unscored > 0) {
            $notes[] = "$unscored accepted task(s) have no rubric score on the approving decision.";
        }

        return [
            'value' => Score::quality($scored),
            'numerator' => $numerator,
            'denominator' => $denominator,
            'provisional' => $reopened > 0 || $unscored > 0,
            'notes' => $notes,
            'sources' => $sources,
            'evidence' => $evidence,
        ];
    }

    /**
     * D = 100 x on-time accepted output points / all due output points in the period.
     * Cancelled work is no longer due. Due work without accepted output stays in the denominator.
     */
    private function deadlines(array $work): array
    {
        $onTime = 0.0;
        $due = 0.0;
        $incomplete = 0;
        $late = 0;
        $sources = [];
        $evidence = [];
        foreach ($work as $w) {
            if ($w['cancelled'] || $w['undated']) {
                continue; // cancelled work is no longer due; undated work was never due
            }
            $due += $w['points'];
            if ($w['credit'] === null) {
                $incomplete++;
                $sources[] = ['type' => 'task', 'id' => $w['task']->id, 'label' => $w['task']->title.' (incomplete)'];
                $evidence[] = self::evidence(0, $w['points'], 'task', $w['task']->id, (int) $w['task']->baseline_version, $w['task']->title.' (incomplete)');

                continue;
            }
            $onTime += $w['onTime'] ? $w['accepted'] : 0.0;
            $late += $w['onTime'] ? 0 : 1;
            $label = $w['task']->title.($w['onTime'] ? ' (on time)' : ' (late)');
            $sources[] = ['type' => 'task', 'id' => $w['task']->id, 'label' => $label];
            $evidence[] = $w['submission']
                ? self::evidence($w['onTime'] ? $w['accepted'] : 0, $w['points'], 'submission', $w['submission']->id, (int) $w['submission']->sequence, $label)
                : self::evidence(0, $w['points'], 'task', $w['task']->id, (int) $w['task']->baseline_version, $label);
        }

        $notes = [];
        if ($incomplete > 0) {
            $notes[] = "$incomplete due task(s) have no accepted output and are shown as incomplete.";
        }
        if ($late > 0) {
            $notes[] = "$late accepted task(s) were submitted after the agreed due time.";
        }

        return [
            'value' => Score::ratio100($onTime, $due),
            'numerator' => $onTime,
            'denominator' => $due,
            'provisional' => $incomplete > 0,
            'notes' => $notes,
            'sources' => $sources,
            'evidence' => $evidence,
        ];
    }

    /* ------------------------------------------------------------------ L: work-log accuracy */

    /**
     * L = 100 x accepted reconciled logged minutes / submitted logged minutes, combined per day:
     *
     *   L = 100 x sum(weight_d x accepted_d / submitted_d) / sum(weight_d)
     *
     * A scheduled day is weighted by its eligible scheduled minutes, and a scheduled day without any
     * work log scores zero for that whole allocation, so leaving a log out can never raise accuracy.
     * A log on an unscheduled day is weighted by its own submitted minutes. Logs still waiting for
     * review are neither accepted nor rejected: they are left out and make the component provisional.
     */
    private function workLogs(string $employeeId, Collection $attendance, string $periodStart, string $periodEnd, string $today): array
    {
        $logs = WorkLog::query()
            ->where('employee_id', $employeeId)
            ->whereDate('business_date', '>=', $periodStart)
            ->whereDate('business_date', '<=', $periodEnd)
            ->orderBy('business_date')->orderBy('created_at')->orderBy('id')
            ->get();
        // A corrected log is superseded by its correction and is not counted twice.
        $superseded = WorkLog::query()->where('employee_id', $employeeId)->whereIn('correction_of', $logs->pluck('id'))->pluck('correction_of')->flip();
        $byDate = $logs->reject(fn (WorkLog $l) => $superseded->has($l->id))->groupBy(fn (WorkLog $l) => $l->business_date->toDateString());
        $eligibleByDate = [];
        $attendanceIds = [];
        foreach ($attendance as $row) {
            $date = $row->business_date->toDateString();
            $eligibleByDate[$date] = (int) $row->scheduled_minutes;
            $attendanceIds[$date] = $row->id;
        }

        $dates = array_unique(array_merge(array_keys(array_filter($eligibleByDate)), $byDate->keys()->all()));
        sort($dates);

        $numerator = 0.0;
        $denominator = 0.0;
        $missing = 0;
        $pending = 0;
        $sources = [];
        $evidence = [];
        foreach ($dates as $date) {
            $eligible = $eligibleByDate[$date] ?? 0;
            $dayLogs = $byDate->get($date, collect());
            $submitted = 0;
            $accepted = 0;
            foreach ($dayLogs as $log) {
                $minutes = (int) $log->duration_minutes;
                if (! in_array($log->status, ['APPROVED', 'REJECTED'], true)) {
                    $pending++;

                    continue;
                }
                $ok = $log->status === 'APPROVED' ? max(0, min((int) ($log->approved_minutes ?? $minutes), $minutes)) : 0;
                $submitted += $minutes;
                $accepted += $ok;
                $evidence[] = self::evidence($ok, $minutes, 'work_log', $log->id, null, $date);
                if ($ok < $minutes) {
                    $sources[] = ['type' => 'work_log', 'id' => $log->id, 'label' => "$date: $ok / $minutes min accepted"];
                }
            }

            if ($dayLogs->isEmpty()) {
                if ($date >= $today) {
                    continue; // the day is not over; its log is not missing yet
                }
                $missing++;
                $denominator += $eligible;
                $sources[] = ['type' => 'daily_attendance', 'id' => $attendanceIds[$date], 'label' => "$date: no work log ($eligible eligible min score zero)"];
                $evidence[] = self::evidence(0, $eligible, 'daily_attendance', $attendanceIds[$date], null, "Missing daily log $date");

                continue;
            }
            if ($submitted <= 0) {
                continue; // only logs awaiting review
            }
            $weight = $eligible > 0 ? $eligible : $submitted;
            $numerator += $weight * min($accepted / $submitted, 1);
            $denominator += $weight;
        }

        $notes = [];
        if ($missing > 0) {
            $notes[] = "$missing scheduled day(s) without a work log score zero.";
        }
        if ($pending > 0) {
            $notes[] = "$pending log(s) awaiting review are not counted yet.";
        }

        return [
            'value' => Score::ratio100($numerator, $denominator),
            'numerator' => $numerator,
            'denominator' => $denominator,
            'provisional' => $pending > 0,
            'notes' => $notes,
            'sources' => $sources,
            'evidence' => $evidence,
        ];
    }

    /* ------------------------------------------------------------------ helpers */

    private static function evidence(int|float $numerator, int|float $denominator, string $type, ?string $id, ?int $version, ?string $label): array
    {
        return [
            'numerator' => round((float) $numerator, 2),
            'denominator' => round((float) $denominator, 2),
            'sourceType' => $type,
            'sourceId' => $id,
            'sourceVersion' => $version,
            'label' => $label === null ? null : mb_substr($label, 0, 250),
        ];
    }

    /** Whole numbers stay integers in JSON; everything else is rounded to two decimals. */
    private static function number(int|float $value): int|float
    {
        $rounded = round((float) $value, 2);

        return floor($rounded) === $rounded ? (int) $rounded : $rounded;
    }

    private static function points(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
