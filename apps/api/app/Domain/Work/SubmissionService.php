<?php

namespace App\Domain\Work;

use App\Models\MediaAsset;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\WorkLog;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Versioning;

/**
 * Submissions (specification section 7). A draft is an editable workspace; pressing Submit freezes
 * its summary and file associations as the next immutable version of the task. Draft uploads are not
 * submissions. Call every method inside a database transaction.
 */
final class SubmissionService
{
    /**
     * Create (or return) the caller's editable draft for the next version.
     *
     * @return array{0:array<string,mixed>,1:bool} [SubmissionView, created]
     */
    public static function draft(string $taskId): array
    {
        $task = WorkAccess::task($taskId, lock: true);
        if (! WorkAccess::permissions($task)['canSubmit']) {
            Api::forbidden('Only the assignee can prepare a submission while the task is in progress or awaiting revision.');
        }
        $me = Ctx::employeeId();

        $existing = Submission::query()->where('task_id', $task->id)->where('state', 'DRAFT')->where('author_id', $me)->orderByDesc('sequence')->first();
        if ($existing !== null) {
            return [Presenter::submission($existing), false];
        }

        // Version numbers increase monotonically per task (unique task_id + sequence).
        $sequence = (int) Submission::query()->where('task_id', $task->id)->max('sequence') + 1;
        $previous = Submission::query()->where('task_id', $task->id)->where('state', '!=', 'DRAFT')->orderByDesc('sequence')->first();
        $draft = Submission::query()->create([
            'task_id' => $task->id,
            'sequence' => $sequence,
            'author_id' => $me,
            'summary' => '',
            'state' => 'DRAFT',
            'work_log_ids' => [],
        ]);

        // Unchanged files from the previous version can be reused by immutable media reference.
        return [Presenter::submission($draft) + ['previousMedia' => $previous ? Presenter::submission($previous)['media'] : []], true];
    }

    /** @param  array<string,mixed>  $data  validated body: summary, removeMediaIds, reuseMediaIds, workLogIds */
    public static function updateDraft(string $id, array $data): array
    {
        $me = Ctx::employeeId();
        $submission = WorkAccess::isUuid($id) ? Submission::query()->lockForUpdate()->find($id) : null;
        if ($submission === null || $me === null || $submission->author_id !== $me) {
            Api::notFound('Submission not found.');
        }
        if ($submission->state !== 'DRAFT') {
            Api::invalidTransition('Submitted versions are immutable.');
        }

        if (array_key_exists('summary', $data)) {
            $submission->summary = mb_substr((string) ($data['summary'] ?? ''), 0, 5000);
        }
        if (! empty($data['removeMediaIds'])) {
            $remove = array_values(array_filter($data['removeMediaIds'], [WorkAccess::class, 'isUuid']));
            if ($remove !== []) {
                // Only the draft's link is dropped; the media asset keeps its own lifecycle.
                SubmissionFile::query()->where('submission_id', $submission->id)->whereIn('media_id', $remove)->delete();
            }
        }
        if (! empty($data['reuseMediaIds'])) {
            $taskSubmissionIds = Submission::query()->where('task_id', $submission->task_id)->pluck('id');
            $allowed = SubmissionFile::query()->whereIn('submission_id', $taskSubmissionIds)->pluck('media_id')->flip();
            $current = SubmissionFile::query()->where('submission_id', $submission->id)->pluck('media_id')->flip();
            $order = (int) SubmissionFile::query()->where('submission_id', $submission->id)->max('display_order');
            foreach ($data['reuseMediaIds'] as $mediaId) {
                if (is_string($mediaId) && isset($allowed[$mediaId]) && ! isset($current[$mediaId])) {
                    SubmissionFile::query()->create(['submission_id' => $submission->id, 'media_id' => $mediaId, 'purpose' => 'OUTPUT', 'display_order' => ++$order]);
                    $current[$mediaId] = true;
                }
            }
        }
        if (array_key_exists('links', $data)) {
            // The whole list is replaced: the composer sends what the author sees.
            $submission->links = SubmissionLinks::normalize($data['links'] ?? []);
        }
        if (array_key_exists('workLogIds', $data)) {
            $requested = array_values(array_unique($data['workLogIds'] ?? []));
            $ids = array_values(array_filter($requested, [WorkAccess::class, 'isUuid']));
            $own = $ids === [] ? 0 : WorkLog::query()->whereIn('id', $ids)->where('employee_id', $me)->where('task_id', $submission->task_id)->count();
            if (count($ids) !== count($requested) || $own !== count($ids)) {
                Api::validation(['workLogIds' => 'Reference your own work logs for this task.']);
            }
            $submission->work_log_ids = $ids;
        }
        $submission->save();

        return Presenter::submission($submission);
    }

    /**
     * Freeze the draft as the next immutable version and move the task to Submitted.
     *
     * @return array{submission:array<string,mixed>,task:array<string,mixed>}
     */
    public static function submit(string $id, ?string $summaryInput, ?int $expectedVersion): array
    {
        $me = Ctx::employeeId();
        $found = WorkAccess::isUuid($id) ? Submission::query()->find($id) : null;
        if ($found === null || $me === null || $found->author_id !== $me) {
            Api::notFound('Submission not found.');
        }
        // Lock order is always task first, then submission.
        $task = WorkAccess::task($found->task_id, lock: true);
        Versioning::checkValue($expectedVersion, $task);
        $submission = Submission::query()->lockForUpdate()->find($found->id);
        if ($submission->state !== 'DRAFT') {
            Api::invalidTransition('This version was already submitted.');
        }
        if (! in_array($task->state, ['IN_PROGRESS', 'REVISION_REQUESTED'], true)) {
            Api::fail(409, 'INVALID_TRANSITION', "The task isn't accepting submissions right now.", ['latest' => $task->toApi()]);
        }
        if ($task->assignee_id !== $me) {
            Api::forbidden('Only the current assignee can submit work for this task.');
        }
        WorkAccess::ensureProjectWritable(WorkAccess::projectOf($task));
        if ($task->reviewer_id === null) {
            // Submitted work must have someone who can review it; never leave it unreviewable.
            Api::fail(409, 'INVALID_TRANSITION', 'This task has no reviewer yet. Ask the project manager to set one.', ['latest' => $task->toApi()]);
        }

        $summary = trim((string) ($summaryInput ?? $submission->summary ?? ''));
        $errors = [];
        if (mb_strlen($summary) < 10) {
            $errors['summary'] = 'Describe the delivered work (at least 10 characters).';
        }
        $mediaIds = $submission->mediaIds();
        if ($mediaIds === [] && ($submission->links ?? []) === []) {
            $errors['files'] = 'Attach at least one file or link.';
        } elseif ($mediaIds !== []) {
            // Every file must be AVAILABLE: bytes received, scanned clean and transferred.
            $available = MediaAsset::query()->whereIn('id', $mediaIds)->where('state', 'AVAILABLE')->count();
            $notReady = count(array_unique($mediaIds)) - $available;
            if ($notReady > 0) {
                $errors['files'] = "$notReady file(s) are not available yet. Wait for scanning and transfer to finish.";
            }
        }
        if ($errors) {
            Api::validation($errors, "The submission isn't ready yet.");
        }

        Submission::query()->where('task_id', $task->id)->where('state', 'SUBMITTED')->where('id', '!=', $submission->id)
            ->update(['state' => 'SUPERSEDED', 'updated_at' => now()]);
        $now = now();
        $submission->forceFill(['summary' => mb_substr($summary, 0, 5000), 'state' => 'SUBMITTED', 'submitted_at' => $now, 'frozen_at' => $now])->save();

        $from = $task->state;
        $task->state = 'SUBMITTED';
        History::task($task, 'submit', $from, 'SUBMITTED', "Version {$submission->sequence}");
        Notifier::employee($task->reviewer_id, 'ASSIGNMENT', "Review waiting: {$task->title}", (Ctx::employee()?->display_name ?? 'The assignee')." submitted v{$submission->sequence}.", "/tasks/{$task->id}/review");
        Audit::log('submission.submit', 'Submission', $submission->id, ['after' => ['taskId' => $task->id, 'sequence' => $submission->sequence]]);

        return ['submission' => Presenter::submission($submission), 'task' => $task->toApi()];
    }

    /** Latest submitted version of a task (the only one a reviewer can decide on). */
    public static function current(Task $task): ?Submission
    {
        return Submission::query()->where('task_id', $task->id)->where('state', 'SUBMITTED')->orderByDesc('sequence')->first();
    }
}
