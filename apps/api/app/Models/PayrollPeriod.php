<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Payroll period in the organization timezone and currency. */
class PayrollPeriod extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'payroll_periods';

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'start' => $this->start_date?->toDateString(),
            'end' => $this->end_date?->toDateString(),
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'state' => $this->state,
        ];
    }
}
