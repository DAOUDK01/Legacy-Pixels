<?php

namespace App\Domain\Work;

use App\Models\MediaAsset;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;

/**
 * Comments and reference attachments on a task (specification sections 5 and 6): comment edits
 * preserve history; removing an attachment is a permissioned tombstone, never a deletion.
 * Call every method inside a database transaction.
 */
final class Collaboration
{
    private const MAX_COMMENT = 4000;

    /** @param  array<string,mixed>  $data  validated body: body, anchor{submissionId, mediaId} */
    public static function comment(string $taskId, array $data): TaskComment
    {
        $task = WorkAccess::task($taskId);
        $perms = WorkAccess::permissions($task);
        $me = Ctx::employeeId();
        if (! $perms['canComment'] || $me === null) {
            Api::forbidden("You can't comment on this task.");
        }
        $text = self::body($data['body'] ?? null);
        [$anchorSubmission, $anchorMedia] = self::anchor($task, $data['anchor'] ?? null, $perms['isManager']);

        $comment = TaskComment::query()->create([
            'task_id' => $task->id,
            'author_id' => $me,
            'body' => $text,
            'anchor_submission_id' => $anchorSubmission,
            'anchor_media_id' => $anchorMedia,
        ]);

        $target = $me === $task->assignee_id ? $task->reviewer_id : $task->assignee_id;
        if ($target !== null && $target !== $me) {
            Notifier::employee($target, 'ASSIGNMENT', "New comment on {$task->title}", mb_substr($text, 0, 120), "/tasks/{$task->id}");
        }

        return $comment;
    }

    /** Only the author edits a comment; the previous text is kept in edit_history. */
    public static function editComment(string $taskId, string $commentId, array $data): TaskComment
    {
        $task = WorkAccess::task($taskId);
        $comment = WorkAccess::isUuid($commentId)
            ? TaskComment::query()->where('task_id', $task->id)->lockForUpdate()->find($commentId)
            : null;
        if ($comment === null) {
            Api::notFound('Comment not found.');
        }
        $me = Ctx::employeeId();
        if ($me === null || $comment->author_id !== $me) {
            Api::forbidden('Only the author can edit a comment.');
        }
        if (! WorkAccess::permissions($task)['canComment']) {
            Api::forbidden("You can't comment on this task.");
        }
        $text = self::body($data['body'] ?? null);
        if ($text === $comment->body) {
            return $comment;
        }

        $history = $comment->edit_history ?? [];
        // Each entry keeps the text that was replaced and when it was replaced.
        $history[] = ['body' => $comment->body, 'editedAt' => Api::ts(now())];
        $comment->forceFill(['body' => $text, 'edit_history' => $history, 'edited_at' => now()])->save();
        Audit::log('task.comment.edit', 'TaskComment', $comment->id, ['after' => ['taskId' => $task->id, 'revisions' => count($history)]]);

        return $comment;
    }

    /** @param  array<string,mixed>  $data  validated body: mediaId, purpose */
    public static function attach(string $taskId, array $data): TaskAttachment
    {
        $task = WorkAccess::task($taskId, lock: true);
        $perms = WorkAccess::permissions($task);
        $me = Ctx::employeeId();
        if (! $perms['canComment'] || $me === null) {
            Api::forbidden("You can't add attachments to this task.");
        }
        $mediaId = $data['mediaId'] ?? null;
        $media = WorkAccess::isUuid($mediaId) ? MediaAsset::query()->find($mediaId) : null;
        // A file can be attached by its uploader, or by a manager when it already belongs to this task.
        $ownUpload = $media !== null && $media->uploader_id === $me;
        $ofTask = $media !== null && $perms['isManager'] && SubmissionFile::query()->where('media_id', $media->id)
            ->whereIn('submission_id', Submission::query()->where('task_id', $task->id)->select('id'))->exists();
        if ($media === null || ! in_array($media->category, ['PROJECT_REFERENCE', 'PROJECT_OUTPUT'], true) || ! ($ownUpload || $ofTask)) {
            Api::validation(['mediaId' => 'Unknown file.']);
        }
        if ($media->state !== 'AVAILABLE') {
            Api::validation(['mediaId' => 'The file is not available yet.']);
        }
        if (TaskAttachment::query()->where('task_id', $task->id)->where('media_id', $media->id)->whereNull('removed_at')->exists()) {
            Api::validation(['mediaId' => 'This file is already attached.']);
        }
        $purpose = strtoupper(trim((string) ($data['purpose'] ?? 'REFERENCE')));
        if (! in_array($purpose, ['REFERENCE', 'SOURCE', 'EXPORT', 'THUMBNAIL'], true)) {
            Api::validation(['purpose' => 'Choose a valid purpose.']);
        }

        $attachment = TaskAttachment::query()->create(['task_id' => $task->id, 'media_id' => $media->id, 'purpose' => $purpose, 'added_by' => $me]);
        Audit::log('task.attachment.add', 'Task', $task->id, ['after' => ['attachmentId' => $attachment->id, 'mediaId' => $media->id]]);

        return $attachment;
    }

    /** Tombstone: the row and the media stay; the attachment is only marked as removed. */
    public static function detach(string $taskId, string $attachmentId): TaskAttachment
    {
        $task = WorkAccess::task($taskId, lock: true);
        $attachment = WorkAccess::isUuid($attachmentId)
            ? TaskAttachment::query()->where('task_id', $task->id)->whereNull('removed_at')->lockForUpdate()->find($attachmentId)
            : null;
        if ($attachment === null) {
            Api::notFound('Attachment not found.');
        }
        $perms = WorkAccess::permissions($task);
        $me = Ctx::employeeId();
        if (! ($perms['canEdit'] || ($perms['canComment'] && $me !== null && $attachment->added_by === $me))) {
            Api::forbidden("You can't remove this attachment.");
        }
        $attachment->forceFill(['removed_at' => now(), 'removed_by' => $me])->save();
        Audit::log('task.attachment.remove', 'Task', $task->id, ['before' => ['attachmentId' => $attachment->id, 'mediaId' => $attachment->media_id]]);

        return $attachment;
    }

    private static function body(mixed $value): string
    {
        $text = trim((string) (is_scalar($value) ? $value : ''));
        if ($text === '') {
            Api::validation(['body' => 'Write a comment.']);
        }
        if (mb_strlen($text) > self::MAX_COMMENT) {
            Api::validation(['body' => 'Comments are limited to 4000 characters.']);
        }

        return $text;
    }

    /**
     * A comment may be anchored to a submitted version of this task (and one of its files).
     *
     * @return array{0:?string,1:?string} [submission id, media id]
     */
    private static function anchor(Task $task, mixed $anchor, bool $isManager): array
    {
        $submissionId = is_array($anchor) ? ($anchor['submissionId'] ?? null) : null;
        if ($submissionId === null || $submissionId === '') {
            return [null, null];
        }
        $submission = WorkAccess::isUuid($submissionId) ? Submission::query()->where('task_id', $task->id)->find($submissionId) : null;
        $me = Ctx::employeeId();
        if ($submission === null || ($submission->state === 'DRAFT' && $submission->author_id !== $me && ! $isManager)) {
            Api::validation(['anchor' => 'Unknown submission version.']);
        }
        $mediaId = $anchor['mediaId'] ?? null;
        if ($mediaId === null || $mediaId === '') {
            return [$submission->id, null];
        }
        if (! WorkAccess::isUuid($mediaId) || ! SubmissionFile::query()->where('submission_id', $submission->id)->where('media_id', $mediaId)->exists()) {
            Api::validation(['anchor' => 'Unknown file for this version.']);
        }

        return [$submission->id, $mediaId];
    }
}
