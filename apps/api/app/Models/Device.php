<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Enrolled Windows device bound to one employee. Credential material is never serialized. */
class Device extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'devices';

    protected array $apiHidden = ['public_key', 'credential_hash', 'next_seq', 'revoked_reason', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_seen' => 'datetime',
            'policy_version' => 'integer',
            'next_seq' => 'integer',
        ];
    }
}
