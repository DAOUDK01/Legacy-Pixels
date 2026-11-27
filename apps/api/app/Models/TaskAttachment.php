<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class TaskAttachment extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'task_attachments';

    protected function casts(): array
    {
        return [
            'removed_at' => 'datetime',
        ];
    }
}
