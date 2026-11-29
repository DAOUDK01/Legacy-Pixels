<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\SoftDeletes;

class Asset extends BaseModel
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'assets';

    protected function casts(): array
    {
        return [
            'reference_date' => 'date:Y-m-d',
            'version' => 'integer',
        ];
    }
}
