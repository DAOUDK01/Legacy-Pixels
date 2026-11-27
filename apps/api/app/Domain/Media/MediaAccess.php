<?php

namespace App\Domain\Media;

use App\Models\EmployeeDocument;
use App\Models\MediaAsset;
use App\Models\Screenshot;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TrackingSession;
use App\Models\UploadIntent;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Support\Str;

/**
 * Who may open a media asset (specification sections 3, 18 and 25). Checked on every request, for the
 * metadata call and again when bytes are streamed; a ticket never replaces this check.
 *
 *  - project media: the uploader, and anyone who may see a task the file belongs to (assignee,
 *    reviewer, project manager, managers and owner in scope)
 *  - screenshots: the employee they show, or monitoring.evidence.read for that employee; a capture
 *    under privacy review additionally needs monitoring.restrict
 *  - payslips: the employee, or payroll.read
 *  - HR documents: the employee, or employee.private.read
 *  - anything else: only the user who produced it
 */
final class MediaAccess
{
    /** The asset if the caller may open it, otherwise 404 (absent and invisible are indistinguishable). */
    public static function resolve(string $id): MediaAsset
    {
        $media = Str::isUuid($id) ? MediaAsset::query()->find($id) : null;
        if ($media === null || $media->state === 'DELETED') {
            Api::notFound('File not found.');
        }
        if (! self::allowed($media)) {
            Audit::denied('media.access', 'MediaAsset', $media->id, 'Not permitted to open this file');
            Api::notFound('File not found.');
        }
        if ($media->category === 'SCREENSHOT' && ! Authz::can('monitoring.restrict')
            && Screenshot::query()->where('media_id', $media->id)->where('restricted', true)->exists()) {
            Audit::denied('media.access', 'MediaAsset', $media->id, 'Capture restricted pending privacy review');
            Api::forbidden('This capture is restricted pending a privacy review.');
        }

        return $media;
    }

    public static function allowed(MediaAsset $media): bool
    {
        $me = Ctx::employeeId();

        switch ($media->category) {
            case 'PROJECT_OUTPUT':
            case 'PROJECT_REFERENCE':
                if ($me !== null && $media->uploader_id === $me) {
                    return true;
                }
                foreach (self::tasksOf($media) as $task) {
                    if (Authz::canSeeTask($task)) {
                        return true;
                    }
                }

                return false;

            case 'SCREENSHOT':
                $subject = Screenshot::query()->where('media_id', $media->id)->value('employee_id') ?? self::subjectOf($media);

                return $subject !== null && Authz::can('monitoring.evidence.read') && Authz::canSeeEmployee('monitoring.evidence.read', $subject);

            case 'PAYSLIP':
                $subject = self::subjectOf($media);

                return $subject !== null && (Authz::canSeeEmployee('payslip.read', $subject) || Authz::canSeeEmployee('payroll.read', $subject));

            case 'HR_DOCUMENT':
                $subject = EmployeeDocument::query()->where('media_id', $media->id)->value('employee_id') ?? self::subjectOf($media);

                return $subject !== null && (Authz::isSelf($subject) || Authz::canSeeEmployee('employee.private.read', $subject));

            default:
                return $me !== null && $media->uploader_id === $me;
        }
    }

    /** Tasks the file belongs to: through submissions, task attachments, its owner and its upload intent. */
    private static function tasksOf(MediaAsset $media): iterable
    {
        $ids = Submission::query()
            ->whereIn('id', SubmissionFile::query()->where('media_id', $media->id)->select('submission_id'))
            ->pluck('task_id')
            ->merge(TaskAttachment::query()->where('media_id', $media->id)->whereNull('removed_at')->pluck('task_id'))
            ->merge(UploadIntent::query()->where('media_id', $media->id)->whereNotNull('task_id')->pluck('task_id'));
        if ($media->owner_type === 'task' && $media->owner_id) {
            $ids->push($media->owner_id);
        }
        if ($media->owner_type === 'submission' && $media->owner_id) {
            $ids = $ids->merge(Submission::query()->whereKey($media->owner_id)->pluck('task_id'));
        }

        return $ids->unique()->isEmpty() ? [] : Task::query()->whereIn('id', $ids->unique()->values())->get();
    }

    /** Employee a sensitive asset is about. */
    private static function subjectOf(MediaAsset $media): ?string
    {
        if ($media->owner_type === 'employee' && $media->owner_id) {
            return $media->owner_id;
        }
        if ($media->owner_type === 'session' && $media->owner_id) {
            return TrackingSession::query()->whereKey($media->owner_id)->value('employee_id');
        }

        return null;
    }
}
