<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class Notification extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'notifications';

    protected array $apiHidden = ['event_key', 'organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'mandatory' => 'boolean',
            'deliver_after' => 'datetime',
            'read_at' => 'datetime',
        ];
    }
}
