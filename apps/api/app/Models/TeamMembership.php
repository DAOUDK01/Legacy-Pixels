<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class TeamMembership extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'team_memberships';

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
        ];
    }
}
