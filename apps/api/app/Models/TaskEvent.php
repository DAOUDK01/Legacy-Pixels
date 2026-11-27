<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToOrganization;

/** Every task transition: actor, before/after state, reason, timestamp and resulting version. */
class TaskEvent extends BaseModel
{
    use BelongsToOrganization, AppendOnly;

    protected $table = 'task_events';

    public $timestamps = false;

    protected array $apiHidden = ['organization_id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'resulting_version' => 'integer',
        ];
    }
}
