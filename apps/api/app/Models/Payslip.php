<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Immutable payslip snapshot published when the owner approves a run. */
class Payslip extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'payslips';

    protected array $apiHidden = ['withdrawn_at', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'gross' => 'decimal:2',
            'deductions' => 'decimal:2',
            'net' => 'decimal:2',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }
}
