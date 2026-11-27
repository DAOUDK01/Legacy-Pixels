<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class MediaTicket extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'media_tickets';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
