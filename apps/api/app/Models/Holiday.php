<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;

class Holiday extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['date'];

    protected $table = 'holidays';

    protected array $apiHidden = ['organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
        ];
    }
}
