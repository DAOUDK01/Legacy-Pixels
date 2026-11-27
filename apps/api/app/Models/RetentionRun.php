<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class RetentionRun extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'retention_runs';

    protected array $apiHidden = ['organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'ran_at' => 'datetime',
            'eligible' => 'integer',
            'deleted' => 'integer',
            'held' => 'integer',
            'failed' => 'integer',
        ];
    }
}
