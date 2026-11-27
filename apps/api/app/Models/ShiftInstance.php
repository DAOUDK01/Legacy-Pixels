<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;

class ShiftInstance extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['business_date'];

    protected $table = 'shift_instances';

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d',
            'scheduled_start' => 'datetime',
            'scheduled_end' => 'datetime',
            'eligible_minutes' => 'integer',
            'adjustments' => 'array',
        ];
    }
}
