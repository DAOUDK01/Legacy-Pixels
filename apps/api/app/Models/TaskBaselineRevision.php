<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class TaskBaselineRevision extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'task_baseline_revisions';

    protected function casts(): array
    {
        return [
            'points_before' => 'decimal:2',
            'points_after' => 'decimal:2',
            'due_before' => 'datetime',
            'due_after' => 'datetime',
            'effective_at' => 'datetime',
            'baseline_version' => 'integer',
        ];
    }
}
