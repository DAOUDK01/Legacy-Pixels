<?php

namespace Tests\Feature\Performance;

use App\Models\ApprovalCredit;
use App\Models\DailyAttendance;
use App\Models\ReviewDecision;
use App\Models\Submission;
use App\Models\Task;
use App\Models\TaskBaselineRevision;
use App\Models\WorkLog;
use App\Support\Ctx;
use App\Support\Tz;
use Database\Seeders\Demo;
use Illuminate\Support\Carbon;

/**
 * Builders for the raw inputs of the productivity score. Tests create exactly the attendance days,
 * tasks, submissions, decisions, credits and work logs they need, in a month far away from the demo
 * data (June 2025), so nothing depends on what the seeder or another domain materialized.
 */
trait BuildsScoreInputs
{
    protected const TZ = 'Asia/Karachi';

    protected const START = '2025-06-01';

    protected const END = '2025-06-30';

    /** The ten working days used by most scenarios (two full weeks). */
    protected const DAYS = ['2025-06-02', '2025-06-03', '2025-06-04', '2025-06-05', '2025-06-06', '2025-06-09', '2025-06-10', '2025-06-11', '2025-06-12', '2025-06-13'];

    protected function useDemoOrganization(): void
    {
        Ctx::setOrganization(Demo::org());
    }

    protected function local(string $date, string $hhmm = '18:00'): Carbon
    {
        return Tz::zonedToUtc($date, $hhmm, self::TZ);
    }

    protected function day(string $persona, string $date, int $scheduled = 480, int $credited = 480, string $status = 'PRESENT', array $extra = []): DailyAttendance
    {
        return DailyAttendance::query()->create($extra + [
            'employee_id' => $this->emp($persona), 'business_date' => $date, 'shift_name' => 'Day shift',
            'scheduled_minutes' => $scheduled, 'credited_minutes' => $credited, 'status' => $status, 'provisional' => false,
            'computed_at' => now(),
        ]);
    }

    protected function task(string $persona, string $dueDate, string $points, string $state = 'APPROVED', array $extra = []): Task
    {
        static $n = 0;
        $n++;

        return Task::query()->create($extra + [
            'project_id' => $this->id('prj-brand'), 'title' => "Score input task $n", 'brief' => 'Test input',
            'assignee_id' => $this->emp($persona), 'reviewer_id' => $this->emp('zara'), 'state' => $state, 'priority' => 'MEDIUM',
            'baseline_points' => $points, 'baseline_due_at' => $this->local($dueDate), 'due_at' => $this->local($dueDate),
            'baseline_version' => 1, 'rubric_version' => 1, 'version' => 1, 'created_by' => $this->emp('hamza'),
        ]);
    }

    protected function submit(Task $task, string $date, string $hhmm = '12:00', int $sequence = 1): Submission
    {
        $at = $this->local($date, $hhmm);

        return Submission::query()->create([
            'task_id' => $task->id, 'sequence' => $sequence, 'author_id' => $task->assignee_id, 'summary' => "Version $sequence",
            'state' => 'SUBMITTED', 'work_log_ids' => [], 'submitted_at' => $at, 'frozen_at' => $at,
        ]);
    }

    protected function requestRevision(Task $task, Submission $submission, string $date): ReviewDecision
    {
        $submission->forceFill(['state' => 'SUPERSEDED'])->save();

        return ReviewDecision::query()->create([
            'submission_id' => $submission->id, 'task_id' => $task->id, 'reviewer_id' => $this->emp('zara'), 'decision' => 'REQUEST_REVISION',
            'rubric_version' => 1, 'feedback' => 'Please address the checklist items.', 'decided_at' => $this->local($date, '11:00'),
        ]);
    }

    /** Approve one exact submission version: the decision with its rubric score plus the single output credit. */
    protected function approve(Task $task, Submission $submission, string $quality, string $date): ApprovalCredit
    {
        $at = $this->local($date, '11:00');
        ReviewDecision::query()->create([
            'submission_id' => $submission->id, 'task_id' => $task->id, 'reviewer_id' => $this->emp('zara'), 'decision' => 'APPROVE',
            'rubric_scores' => ['brief' => 90, 'technical' => 85, 'presentation' => 80, 'organization' => 100], 'rubric_comments' => [],
            'rubric_version' => 1, 'weighted_quality' => $quality, 'feedback' => 'Approved.', 'decided_at' => $at,
        ]);
        $task->forceFill(['state' => 'APPROVED'])->save();

        return ApprovalCredit::query()->create([
            'task_id' => $task->id, 'baseline_version' => $task->baseline_version, 'submission_id' => $submission->id,
            'credited_employee_id' => $submission->author_id, 'points' => $task->baseline_points, 'credited_at' => $at,
        ]);
    }

    /** Submit on $submitDate and approve on $approveDate in one go. */
    protected function accepted(string $persona, string $dueDate, string $points, string $quality, ?string $submitDate = null, ?string $approveDate = null): Task
    {
        $task = $this->task($persona, $dueDate, $points, 'SUBMITTED');
        $this->approve($task, $this->submit($task, $submitDate ?? $dueDate), $quality, $approveDate ?? $dueDate);

        return $task;
    }

    /** What the work domain does on a manager reopen: reversal row, original credit marked reversed. */
    protected function reopen(Task $task): void
    {
        foreach (ApprovalCredit::query()->where('task_id', $task->id)->whereNull('reversed_at')->whereNull('reversal_of')->get() as $credit) {
            ApprovalCredit::query()->create([
                'task_id' => $credit->task_id, 'baseline_version' => $credit->baseline_version, 'submission_id' => $credit->submission_id,
                'credited_employee_id' => $credit->credited_employee_id, 'points' => '-'.$credit->points, 'reversal_of' => $credit->id, 'credited_at' => now(),
            ]);
            $credit->forceFill(['reversed_at' => now()])->save();
        }
        $task->forceFill(['state' => 'REVISION_REQUESTED'])->save();
    }

    protected function reassign(Task $task, string $fromPersona, string $toPersona, bool $withBaselineRevision = true): void
    {
        if ($withBaselineRevision) {
            TaskBaselineRevision::query()->create([
                'task_id' => $task->id, 'baseline_version' => $task->baseline_version,
                'assignee_before' => $this->emp($fromPersona), 'assignee_after' => $this->emp($toPersona),
                'reason' => 'Workload rebalanced', 'approver_id' => $this->emp('hamza'), 'effective_at' => now(),
            ]);
        }
        $task->forceFill(['assignee_id' => $this->emp($toPersona)])->save();
    }

    protected function log(string $persona, Task $task, string $date, int $minutes, ?int $approved, string $status = 'APPROVED', array $extra = []): WorkLog
    {
        return WorkLog::query()->create($extra + [
            'employee_id' => $this->emp($persona), 'task_id' => $task->id, 'business_date' => $date, 'duration_minutes' => $minutes,
            'description' => 'Production work', 'source' => 'MANUAL', 'status' => $status, 'approved_minutes' => $approved,
            'reviewer_id' => $status === 'SUBMITTED' ? null : $this->emp('hamza'),
        ]);
    }

    /**
     * The normative example of section 13 for one employee in June 2025:
     * A = 4320/4800 = 90, O = 16/20 = 80, Q = 1360/16 = 85, D = 16/16 = 100, L = 4560/4800 = 95 -> 88.0.
     *
     * @return array{first:Task,second:Task,cancelled:Task}
     */
    protected function buildNormativeExample(string $persona): array
    {
        foreach (self::DAYS as $date) {
            $this->day($persona, $date, 480, 432);
        }
        // Submitted before the due time, approved two days after it: reviewer delay is not the employee's.
        $first = $this->accepted($persona, '2025-06-10', '8.00', '90.00', '2025-06-09', '2025-06-12');
        $second = $this->accepted($persona, '2025-06-20', '8.00', '80.00', '2025-06-20', '2025-06-23');
        // Cancelled without a baseline revision: it stays committed, but it is no longer due.
        $cancelled = $this->task($persona, '2025-06-25', '4.00', 'CANCELLED', ['credit_disposition' => 'NO_CREDIT']);
        foreach (self::DAYS as $date) {
            $this->log($persona, $first, $date, 200, 190);
        }

        return ['first' => $first, 'second' => $second, 'cancelled' => $cancelled];
    }

    /** @return array<string,array<string,mixed>> components keyed by A, O, Q, D, L */
    protected function byKey(array $components): array
    {
        return collect($components)->keyBy('key')->all();
    }
}
