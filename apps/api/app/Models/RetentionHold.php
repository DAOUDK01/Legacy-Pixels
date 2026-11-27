<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class RetentionHold extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'retention_holds';

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
        ];
    }
}
