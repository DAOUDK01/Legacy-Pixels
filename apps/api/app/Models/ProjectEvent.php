<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToOrganization;

class ProjectEvent extends BaseModel
{
    use BelongsToOrganization, AppendOnly;

    protected $table = 'project_events';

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
