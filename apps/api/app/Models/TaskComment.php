<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

class TaskComment extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'task_comments';

    protected function casts(): array
    {
        return [
            'edited_at' => 'datetime',
            'edit_history' => 'array',
        ];
    }

    public function toApi(): array
    {
        $row = [
            'id' => $this->id,
            'taskId' => $this->task_id,
            'authorId' => $this->author_id,
            'body' => $this->body,
            'createdAt' => Api::ts($this->created_at),
        ];
        if ($this->edited_at) {
            $row['editedAt'] = Api::ts($this->edited_at);
        }
        if ($this->anchor_submission_id) {
            $row['anchor'] = array_filter(['submissionId' => $this->anchor_submission_id, 'mediaId' => $this->anchor_media_id]);
        }

        return $row;
    }
}
