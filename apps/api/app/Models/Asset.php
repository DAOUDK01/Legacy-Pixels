<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class Asset extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'assets';

    protected function casts(): array
    {
        return [
            'reference_date' => 'date:Y-m-d',
            'version' => 'integer',
        ];
    }
}
