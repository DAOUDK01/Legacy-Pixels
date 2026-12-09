<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

/** Immutable once submitted: summary, file associations and links are frozen at submission. */
class Submission extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'submissions';

    protected function casts(): array
    {
        return [
            'work_log_ids' => 'array',
            'links' => 'array',
            'submitted_at' => 'datetime',
            'frozen_at' => 'datetime',
            'sequence' => 'integer',
        ];
    }

    /** @return list<string> media ids in display order */
    public function mediaIds(): array
    {
        return SubmissionFile::query()->where('submission_id', $this->id)->orderBy('display_order')->orderBy('created_at')->pluck('media_id')->all();
    }

    public function toApi(): array
    {
        return $this->toApiWith($this->mediaIds());
    }

    /** toApi() for callers that already bulk-loaded the file associations (avoids N+1 on lists). */
    public function toApiWith(array $mediaIds): array
    {
        return array_filter([
            'id' => $this->id,
            'taskId' => $this->task_id,
            'sequence' => (int) $this->sequence,
            'authorId' => $this->author_id,
            'summary' => $this->summary ?? '',
            'state' => $this->state,
            'mediaIds' => array_values($mediaIds),
            'links' => array_values($this->links ?? []),
            'workLogIds' => $this->work_log_ids ?? [],
            'submittedAt' => Api::ts($this->submitted_at),
            'frozenAt' => Api::ts($this->frozen_at),
        ], static fn ($v) => $v !== null);
    }
}
