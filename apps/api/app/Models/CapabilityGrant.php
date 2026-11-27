<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Explicit additional capability or time-limited emergency access. */
class CapabilityGrant extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'capability_grants';

    protected function casts(): array
    {
        return [
            'valid_from' => 'date:Y-m-d',
            'valid_to' => 'date:Y-m-d',
            'emergency' => 'boolean',
            'revoked_at' => 'datetime',
        ];
    }
}
