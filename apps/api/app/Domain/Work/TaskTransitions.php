<?php

namespace App\Domain\Work;

use App\Models\ApprovalCredit;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TaskBaselineRevision;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Outbox;
use App\Support\Versioning;

/**
 * Task state machine (specification section 6). States: Draft, Assigned, In progress, Blocked,
 * Submitted, Revision requested, Approved, Completed, Cancelled. Submit / approve / request-revision
 * are driven by submissions and reviews (SubmissionService, ReviewService); everything else is here.
 *
 * Each transition runs with the task row locked, is checked against the caller's allowed transitions
 * for the current state, and appends a task event with the resulting version.
 */
final class TaskTransitions
{
    public const ACTIONS = ['assign', 'start', 'block', 'unblock', 'complete', 'cancel', 'reopen', 'override_dependencies'];

    public const CREDIT_DISPOSITIONS = ['NO_CREDIT', 'REMOVE_FROM_COMMITMENT', 'PARTIAL_BY_MANAGER'];

    /** @param  array<string,mixed>  $data  validated body: action, reason, responsibleParty, creditDisposition */
    public static function apply(string $id, array $data, ?int $expectedVersion): Task
    {
        $task = WorkAccess::task($id, lock: true);
        Versioning::checkValue($expectedVersion, $task);
        $project = WorkAccess::projectOf($task);
        $perms = WorkAccess::permissions($task, $project);

        $action = (string) ($data['action'] ?? '');
        $reason = trim((string) ($data['reason'] ?? ''));
        if (! in_array($action, $perms['transitions'], true)) {
            if (! in_array($action, self::ACTIONS, true)) {
                Api::fail(400, 'VALIDATION_ERROR', 'Unknown transition.');
            }
            if ($perms['isManager'] || $perms['isAssignee']) {
                Api::fail(409, 'INVALID_TRANSITION', "This task can't ".WorkAccess::human($action).' from '.WorkAccess::human($task->state).'.', ['latest' => $task->toApi()]);
            }
            Api::forbidden("You can't perform this transition on this task.");
        }

        $from = $task->state;
        $needReason = static function (string $message = 'A reason is required.') use ($reason): void {
            if (mb_strlen($reason) < 3) {
                Api::validation(['reason' => $message], $message);
            }
        };

        switch ($action) {
            case 'assign':
                $errors = TaskService::assignmentErrors($task->project_id, $task->brief, $task->assignee_id, $task->reviewer_id, $task->estimate_minutes, $task->no_estimate_reason, $task->acceptance_checklist ?? []);
                if ($errors) {
                    Api::validation($errors, 'Complete the required fields before assignment.');
                }
                $task->state = 'ASSIGNED';
                History::task($task, 'assign', $from, 'ASSIGNED');
                Notifier::employee($task->assignee_id, 'ASSIGNMENT', "New task: {$task->title}", WorkAccess::actorName().' assigned you a task.', "/tasks/{$task->id}");
                break;

            case 'override_dependencies':
                $needReason('Record why work may start before predecessors are complete.');
                History::task($task, 'dependency_override', $from, $from, $reason);
                break;

            case 'start':
                $open = Dependencies::incompletePredecessors($task);
                if ($open->isNotEmpty() && ! Dependencies::hasOverride($task)) {
                    $titles = $open->map(fn (Task $p) => Authz::canSeeTask($p) ? $p->title : 'a restricted task')->implode(', ');
                    Api::policyBlocked("Blocked by {$open->count()} incomplete predecessor(s): $titles. Ask your manager for an override.");
                }
                $task->state = 'IN_PROGRESS';
                $task->actual_start_at ??= now();
                History::task($task, 'start', $from, 'IN_PROGRESS');
                break;

            case 'block':
                $needReason('Describe the blocker.');
                $party = trim((string) ($data['responsibleParty'] ?? ''));
                if ($party === '') {
                    Api::validation(['responsibleParty' => 'Name who is responsible for unblocking.']);
                }
                $task->resume_state = $from;
                $task->blocker = ['reason' => $reason, 'responsibleParty' => $party];
                $task->state = 'BLOCKED';
                History::task($task, 'block', $from, 'BLOCKED', "$reason (responsible: $party)");
                if ($perms['isAssignee']) {
                    Notifier::employee($project?->manager_id, 'ASSIGNMENT', "Task blocked: {$task->title}", $reason, "/tasks/{$task->id}");
                }
                break;

            case 'unblock':
                $task->state = $task->resume_state ?? 'IN_PROGRESS';
                $task->blocker = null;
                $task->resume_state = null;
                History::task($task, 'unblock', $from, $task->state, $reason);
                break;

            case 'complete':
                // Administrative closure of accepted output: nothing may still be pending on the task.
                $draftIds = Submission::query()->where('task_id', $task->id)->where('state', 'DRAFT')->pluck('id');
                if ($draftIds->isNotEmpty() && SubmissionFile::query()->whereIn('submission_id', $draftIds)->exists()) {
                    Api::policyBlocked('A draft submission with files is still open. Clear it before closing the task.');
                }
                $task->state = 'COMPLETED';
                History::task($task, 'complete', $from, 'COMPLETED', $reason);
                break;

            case 'cancel':
                $needReason('Cancellation requires a reason.');
                $disposition = (string) ($data['creditDisposition'] ?? 'NO_CREDIT');
                if (! in_array($disposition, self::CREDIT_DISPOSITIONS, true)) {
                    Api::validation(['creditDisposition' => 'Choose a credit disposition.']);
                }
                self::cancel($task, $from, $reason, $disposition);
                break;

            case 'reopen':
                $needReason('Reopening approved work requires a reason.');
                $task->state = 'REVISION_REQUESTED';
                History::task($task, 'reopen', $from, 'REVISION_REQUESTED', "$reason — score/payroll impact review triggered");
                // The acceptance is invalidated prospectively: the original credit row is preserved and a
                // reversal row is added, then the score (and any payroll input derived from it) is reviewed.
                $affected = self::reverseActiveCredits($task);
                if ($task->assignee_id !== null) {
                    $affected[] = $task->assignee_id;
                }
                foreach (array_unique($affected) as $employeeId) {
                    Outbox::emit('score.recompute', ['employeeId' => $employeeId]);
                }
                Notifier::employee($task->assignee_id, 'REVISION', "Reopened: {$task->title}", $reason, "/tasks/{$task->id}");
                break;
        }

        Audit::log("task.transition.$action", 'Task', $task->id, [
            'reason' => $reason !== '' ? $reason : null,
            'before' => ['state' => $from],
            'after' => ['state' => $task->state],
        ]);

        return $task;
    }

    /** Any non-terminal state -> Cancelled: reason, credit disposition and pending upload cleanup. No history is deleted. */
    private static function cancel(Task $task, string $from, string $reason, string $disposition): void
    {
        foreach (Submission::query()->where('task_id', $task->id)->where('state', 'DRAFT')->lockForUpdate()->get() as $draft) {
            TaskService::expirePendingMedia($draft);
        }

        $affected = [];
        if ($disposition !== 'PARTIAL_BY_MANAGER') {
            // "No credit" must hold even when the output had already been accepted.
            $affected = self::reverseActiveCredits($task);
        }
        if ($disposition === 'REMOVE_FROM_COMMITMENT' && $task->baseline_points !== '0.00') {
            // Removing the task from the committed points is a baseline revision (old/new, reason, approver).
            $previous = $task->baseline_points;
            $task->baseline_points = '0.00';
            $task->baseline_version = $task->baseline_version + 1;
            TaskBaselineRevision::query()->create([
                'task_id' => $task->id,
                'baseline_version' => $task->baseline_version,
                'points_before' => $previous,
                'points_after' => '0.00',
                'reason' => $reason,
                'approver_id' => Ctx::employeeId(),
                'effective_at' => now(),
            ]);
            if ($task->assignee_id !== null) {
                $affected[] = $task->assignee_id;
            }
        }

        $task->state = 'CANCELLED';
        $task->credit_disposition = $disposition;
        $task->resume_state = null;
        History::task($task, 'cancel', $from, 'CANCELLED', "$reason (credit: ".WorkAccess::human($disposition).')');
        foreach (array_unique($affected) as $employeeId) {
            Outbox::emit('score.recompute', ['employeeId' => $employeeId]);
        }
        Notifier::employee($task->assignee_id, 'ASSIGNMENT', "Task cancelled: {$task->title}", $reason, "/tasks/{$task->id}");
    }

    /**
     * Reverse the task's active output credit with a new row; the original row keeps its points,
     * submission and timestamp and is only marked as reversed.
     *
     * @return list<string> employee ids whose credit changed
     */
    public static function reverseActiveCredits(Task $task): array
    {
        $affected = [];
        $credits = ApprovalCredit::query()->where('task_id', $task->id)->whereNull('reversed_at')->whereNull('reversal_of')->lockForUpdate()->get();
        foreach ($credits as $credit) {
            ApprovalCredit::query()->create([
                'task_id' => $credit->task_id,
                'baseline_version' => $credit->baseline_version,
                'submission_id' => $credit->submission_id,
                'credited_employee_id' => $credit->credited_employee_id,
                'points' => self::negate((string) $credit->points),
                'reversal_of' => $credit->id,
                'credited_at' => now(),
            ]);
            $credit->forceFill(['reversed_at' => now()])->save();
            $affected[] = $credit->credited_employee_id;
        }

        return $affected;
    }

    private static function negate(string $points): string
    {
        return str_starts_with($points, '-') ? substr($points, 1) : '-'.$points;
    }
}
