<?php

namespace App\Domain\Media\Storage;

use App\Domain\Media\UploadPolicy;
use App\Models\MediaAsset;
use App\Models\Screenshot;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TrackingSession;
use App\Models\UploadIntent;
use App\Support\Tz;

/**
 * Server-side placement of a logical asset (specification section 17). The folder hierarchy is derived
 * only from database identifiers, never from caller input:
 *
 *   project media   /projects/{project_uuid}/tasks/{task_uuid}/submissions/{version}/   and  .../references/
 *   sensitive       /monitoring/{employee_uuid}/{yyyy}/{mm}/{dd}/
 *   HR / payroll    /hr/{employee_uuid}/documents|payslips/
 *
 * Folder and file names are UUIDs, dates and fixed words; they never carry names or other personal data.
 */
final class MediaLocation
{
    public const PROJECT = 'project';

    public const SENSITIVE = 'sensitive';

    public const HR = 'hr';

    /**
     * @param  list<string>  $segments  folder names below the drive root
     */
    public function __construct(public readonly string $pool, public readonly array $segments) {}

    public function path(): string
    {
        return implode('/', $this->segments);
    }

    public static function for(MediaAsset $media): self
    {
        return match ($media->category) {
            'PROJECT_OUTPUT', 'PROJECT_REFERENCE' => self::project($media),
            'SCREENSHOT' => self::screenshot($media),
            'HR_DOCUMENT' => new self(self::HR, ['hr', self::subject($media), 'documents']),
            'PAYSLIP' => new self(self::HR, ['hr', self::subject($media), 'payslips']),
            default => new self(self::SENSITIVE, ['exports', $media->created_at?->format('Y') ?? now()->format('Y'), $media->created_at?->format('m') ?? now()->format('m')]),
        };
    }

    /** Stored object name: the logical asset id plus a harmless extension (the original name stays in the database). */
    public static function objectName(MediaAsset $media): string
    {
        $extension = UploadPolicy::extension($media->name);

        return $media->id.(preg_match('/^[a-z0-9]{1,10}$/', $extension) ? '.'.$extension : '');
    }

    private static function project(MediaAsset $media): self
    {
        $submission = null;
        if ($media->owner_type === 'submission' && $media->owner_id) {
            $submission = Submission::query()->find($media->owner_id);
        }
        $submission ??= Submission::query()
            ->whereIn('id', SubmissionFile::query()->where('media_id', $media->id)->select('submission_id'))
            ->orderBy('sequence')->first();

        $taskId = $submission?->task_id
            ?? ($media->owner_type === 'task' ? $media->owner_id : null)
            ?? UploadIntent::query()->where('media_id', $media->id)->value('task_id');
        $task = $taskId ? Task::query()->find($taskId) : null;
        if ($task === null) {
            return new self(self::PROJECT, ['unfiled', $media->created_at?->format('Y') ?? now()->format('Y')]);
        }

        $base = ['projects', $task->project_id, 'tasks', $task->id];

        return $media->category === 'PROJECT_OUTPUT' && $submission !== null
            ? new self(self::PROJECT, [...$base, 'submissions', (string) $submission->sequence])
            : new self(self::PROJECT, [...$base, 'references']);
    }

    private static function screenshot(MediaAsset $media): self
    {
        $shot = Screenshot::query()->where('media_id', $media->id)->first();
        $employeeId = $shot?->employee_id ?? self::subject($media);
        $day = Tz::businessDate($shot?->capture_at ?? $media->created_at ?? now());
        [$year, $month, $date] = explode('-', $day);

        return new self(self::SENSITIVE, ['monitoring', $employeeId, $year, $month, $date]);
    }

    /** Employee the sensitive asset is about. */
    private static function subject(MediaAsset $media): string
    {
        if ($media->owner_type === 'employee' && $media->owner_id) {
            return $media->owner_id;
        }
        if ($media->owner_type === 'session' && $media->owner_id) {
            $employeeId = TrackingSession::query()->whereKey($media->owner_id)->value('employee_id');
            if ($employeeId) {
                return $employeeId;
            }
        }

        return $media->uploader_id ?? 'unassigned';
    }
}
