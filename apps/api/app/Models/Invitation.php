<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class Invitation extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'invitations';

    protected array $apiHidden = ['token_hash', 'created_by', 'employee_id', 'accepted_at', 'organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }
}
