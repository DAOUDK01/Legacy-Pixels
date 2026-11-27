<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;

class AttendanceCorrection extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['business_date'];

    protected $table = 'attendance_corrections';

    protected array $apiHidden = ['organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d',
            'proposed_check_in' => 'datetime',
            'proposed_check_out' => 'datetime',
            'manager_decision_at' => 'datetime',
            'hr_decision_at' => 'datetime',
            'affects_locked_payroll' => 'boolean',
            'revision' => 'integer',
        ];
    }
}
