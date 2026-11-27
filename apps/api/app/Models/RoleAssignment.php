<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Effective-dated role grant with scope; changes are audited. */
class RoleAssignment extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'role_assignments';

    protected function casts(): array
    {
        return [
            'valid_from' => 'date:Y-m-d',
            'valid_to' => 'date:Y-m-d',
            'version' => 'integer',
        ];
    }
}
