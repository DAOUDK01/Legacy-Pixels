<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class ActivityEvent extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'activity_events';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'received_at' => 'datetime',
            'retention_until' => 'datetime',
            'seq' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
