<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class ProjectMember extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'project_members';

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
        ];
    }
}
