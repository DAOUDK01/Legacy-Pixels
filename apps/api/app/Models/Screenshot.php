<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Screenshot metadata. A suppression marker keeps time and reason without an image. */
class Screenshot extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'screenshots';

    protected array $apiHidden = ['restrict_request_reason', 'restrict_requested_at', 'restrict_outcome', 'retention_until', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'capture_at' => 'datetime',
            'restricted' => 'boolean',
            'restrict_requested_at' => 'datetime',
            'retention_until' => 'datetime',
        ];
    }
}
