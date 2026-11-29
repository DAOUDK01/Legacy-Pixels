<?php

namespace App\Domain\Work;

use App\Models\ApprovalCredit;
use App\Models\MediaAsset;
use App\Models\ReviewDecision;
use App\Models\Submission;
use App\Models\Task;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Outbox;
use App\Support\Rubric;
use App\Support\Versioning;

/**
 * Review decisions (specification sections 6, 7 and 24).
 *
 * One transaction: lock the task, verify the task version, the reviewer (assigned, never their own
 * work), the task and submission state, and — for an approval — that every file is AVAILABLE; then
 * insert the decision, the output credit and the task event, bump the task version, audit and enqueue
 * the notification. Any failed guard rolls the whole operation back. The unique indexes on
 * review_decisions.submission_id and approval_credits (one active credit per task baseline) are the
 * last line of defence against duplicate or concurrent approvals.
 */
final class ReviewService
{
    /**
     * @param  array<string,mixed>  $data  validated request body
     * @return array{reviewId:string,taskState:string,taskVersion:int,quality?:string}
     */
    public static function decide(string $submissionId, array $data, ?int $ifMatch): array
    {
        $found = WorkAccess::isUuid($submissionId) ? Submission::query()->find($submissionId) : null;
        if ($found === null) {
            Api::notFound('Submission not found.');
        }
        $task = WorkAccess::task($found->task_id, lock: true);
        // The decision names the task version it was made against (If-Match and/or body taskVersion).
        Versioning::checkValue($ifMatch, $task);
        Versioning::checkValue(isset($data['taskVersion']) ? (int) $data['taskVersion'] : null, $task);

        $me = Ctx::employeeId();
        Authz::require('submission.review');
        if ($me === null || $task->reviewer_id !== $me) {
            Api::forbidden('Only the assigned reviewer can decide on this submission.');
        }
        $submission = Submission::query()->lockForUpdate()->find($found->id);
        if ($submission->author_id === $me || $task->assignee_id === $me) {
            Api::forbidden('You cannot review your own work. Ask the manager to reassign the review.');
        }
        $latest = ['latest' => $task->toApi()];
        if ($task->state !== 'SUBMITTED') {
            Api::fail(409, 'INVALID_TRANSITION', 'This task is not awaiting review.', $latest);
        }
        if ($submission->state !== 'SUBMITTED') {
            Api::fail(409, 'INVALID_TRANSITION', 'Only the latest submitted version can be reviewed.', $latest);
        }
        if (ReviewDecision::query()->where('submission_id', $submission->id)->exists()) {
            Api::fail(409, 'INVALID_TRANSITION', 'A decision already exists for this version.', $latest);
        }

        $decision = $data['decision'] ?? null;
        if ($decision !== 'APPROVE' && $decision !== 'REQUEST_REVISION') {
            Api::validation(['decision' => 'Choose approve or request revision.']);
        }

        $checklist = [];
        foreach ($task->acceptance_checklist ?? [] as $item) {
            $checklist[$item['id']] = ! empty($data['checklist'][$item['id']] ?? null);
        }
        $feedback = trim((string) ($data['feedback'] ?? ''));
        $errors = [];
        $scores = null;
        $comments = null;
        $quality = null;

        if ($decision === 'APPROVE') {
            self::ensureMediaAvailable($submission);
            if (in_array(false, $checklist, true)) {
                $errors['checklist'] = 'All acceptance criteria must be met to approve.';
            }
            if ((int) ($data['rubricVersion'] ?? $task->rubric_version) !== $task->rubric_version) {
                $errors['rubric'] = "This task uses rubric v{$task->rubric_version}.";
            }
            $scores = self::scores($data['scores'] ?? null);
            if (Rubric::scoreErrors($scores) !== []) {
                $errors['rubric'] = 'Score every rubric item with a whole number 0–100.';
            } else {
                $comments = [];
                foreach (array_keys(Rubric::ITEMS) as $key) {
                    $text = trim((string) (is_array($data['rubricComments'] ?? null) && is_scalar($data['rubricComments'][$key] ?? null) ? $data['rubricComments'][$key] : ''));
                    if ($text !== '') {
                        $comments[$key] = mb_substr($text, 0, 2000);
                    }
                }
                foreach (Rubric::commentErrors($scores, $comments) as $field => $message) {
                    $errors['rubric.'.substr($field, strlen('comments.'))] = $message;
                }
                $quality = Rubric::weightedQuality($scores);
            }
        } elseif (mb_strlen($feedback) < 10) {
            $errors['feedback'] = 'Give actionable feedback (at least 10 characters).';
        }
        if ($errors) {
            Api::validation($errors, 'The review is incomplete.');
        }

        $review = ReviewDecision::query()->create([
            'submission_id' => $submission->id,
            'task_id' => $task->id,
            'reviewer_id' => $me,
            'decision' => $decision,
            'rejected' => $decision === 'REQUEST_REVISION' && ! empty($data['rejected']),
            'checklist' => $checklist,
            'rubric_scores' => $scores,
            'rubric_comments' => $decision === 'APPROVE' ? $comments : null,
            'rubric_version' => $task->rubric_version,
            'weighted_quality' => $quality,
            'feedback' => $feedback !== '' ? $feedback : ($decision === 'APPROVE' ? 'Approved.' : ''),
            'decided_at' => now(),
        ]);

        $from = $task->state;
        $reviewer = Ctx::employee()?->display_name ?? 'The reviewer';
        if ($decision === 'APPROVE') {
            // Output is credited once per task baseline, to the author of the accepted version.
            ApprovalCredit::query()->create([
                'task_id' => $task->id,
                'baseline_version' => $task->baseline_version,
                'submission_id' => $submission->id,
                'credited_employee_id' => $submission->author_id,
                'points' => $task->baseline_points,
                'credited_at' => now(),
            ]);
            $task->state = 'APPROVED';
            History::task($task, 'approve', $from, 'APPROVED', "v{$submission->sequence} approved (quality $quality)");
            Outbox::emit('score.recompute', ['employeeId' => $submission->author_id]);
            Notifier::employee($task->assignee_id, 'REVIEW_APPROVED', "{$task->title} approved", "$reviewer approved v{$submission->sequence} (quality $quality).", "/tasks/{$task->id}");
        } else {
            $task->state = 'REVISION_REQUESTED';
            History::task($task, 'request_revision', $from, 'REVISION_REQUESTED', $feedback);
            Notifier::employee($task->assignee_id, 'REVISION', "Revision requested: {$task->title}", "$reviewer requested changes on v{$submission->sequence}.", "/tasks/{$task->id}");
        }

        Audit::log($decision === 'APPROVE' ? 'submission.review.approve' : 'submission.review.request_revision', 'Submission', $submission->id, [
            'after' => array_filter(['decision' => $decision, 'quality' => $quality, 'taskVersion' => $task->version], static fn ($v) => $v !== null),
        ]);

        return array_filter([
            'reviewId' => $review->id,
            'taskState' => $task->state,
            'taskVersion' => $task->version,
            'quality' => $quality,
        ], static fn ($v) => $v !== null);
    }

    /** Review queue: tasks awaiting the caller's decision (or, for managers, their projects' queue). */
    public static function queue(bool $teamScope): array
    {
        $me = Ctx::employeeId();
        $canSeeTeam = Authz::scopeOf('task.manage') !== null;
        $team = $teamScope && $canSeeTeam;

        $tasks = Authz::scopeToVisibleTasks(Task::query()->where('state', 'SUBMITTED'))->get()
            ->filter(fn (Task $t) => $team ? WorkAccess::canManageTask($t) : ($me !== null && $t->reviewer_id === $me))
            ->values();

        $items = [];
        if ($tasks->isNotEmpty()) {
            $taskIds = $tasks->pluck('id');
            $rows = [];
            foreach (Presenter::taskRows($tasks) as $row) {
                $rows[$row['id']] = $row;
            }
            $current = Submission::query()->whereIn('task_id', $taskIds)->where('state', 'SUBMITTED')->orderBy('sequence')->get()->keyBy('task_id');
            $views = [];
            foreach (Presenter::submissions($current->values()) as $view) {
                $views[$view['taskId']] = $view;
            }
            $prior = ReviewDecision::query()->toBase()->whereIn('task_id', $taskIds)->selectRaw('task_id, COUNT(*) AS n')->groupBy('task_id')->pluck('n', 'task_id');
            foreach ($tasks as $task) {
                $items[] = array_filter([
                    'task' => $rows[$task->id],
                    'submission' => $views[$task->id] ?? null,
                    'selfReview' => $task->assignee_id === $task->reviewer_id,
                    'priorDecisions' => (int) ($prior[$task->id] ?? 0),
                ], static fn ($v) => $v !== null);
            }
            usort($items, static fn (array $a, array $b) => strcmp($a['submission']['submittedAt'] ?? '', $b['submission']['submittedAt'] ?? ''));
        }

        $recent = [];
        if ($me !== null) {
            $reviews = ReviewDecision::query()->where('reviewer_id', $me)->orderByDesc('decided_at')->limit(10)->get();
            $titles = Task::withTrashed()->whereIn('id', $reviews->pluck('task_id'))->pluck('title', 'id');
            $sequences = Submission::query()->whereIn('id', $reviews->pluck('submission_id'))->pluck('sequence', 'id');
            foreach ($reviews as $review) {
                $recent[] = ['review' => $review->toApi(), 'taskTitle' => $titles[$review->task_id] ?? '', 'sequence' => (int) ($sequences[$review->submission_id] ?? 0)];
            }
        }

        return ['items' => $items, 'recent' => $recent, 'canSeeTeam' => $canSeeTeam];
    }

    /** Approval is blocked while any submitted file is missing, quarantined, deleted or still in transfer. */
    private static function ensureMediaAvailable(Submission $submission): void
    {
        $mediaIds = array_values(array_unique($submission->mediaIds()));
        // Rows are locked (not just counted) so a concurrent quarantine/delete cannot slip past the check.
        $available = $mediaIds === [] ? 0 : MediaAsset::query()->whereIn('id', $mediaIds)->where('state', 'AVAILABLE')->lockForUpdate()->pluck('id')->count();
        if ($mediaIds === [] || $available !== count($mediaIds)) {
            Api::policyBlocked('Some submitted media is unavailable or quarantined. Approval is blocked until it is resolved.');
        }
    }

    /** Accept JSON integers, integral floats and digit strings as scores (as the portal's Number() does). */
    private static function scores(mixed $raw): array
    {
        $scores = [];
        if (! is_array($raw)) {
            return $scores;
        }
        foreach (array_keys(Rubric::ITEMS) as $key) {
            $value = $raw[$key] ?? null;
            if (is_string($value) && preg_match('/^\d{1,3}$/', $value)) {
                $value = (int) $value;
            } elseif (is_float($value) && floor($value) === $value) {
                $value = (int) $value;
            }
            $scores[$key] = $value;
        }

        return $scores;
    }
}
