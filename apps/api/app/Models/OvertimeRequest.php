<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;

class OvertimeRequest extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['date'];

    protected $table = 'overtime_requests';

    protected array $apiHidden = ['organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'requested_minutes' => 'integer',
            'actual_minutes' => 'integer',
            'approved_minutes' => 'integer',
            'approval_to_work' => 'boolean',
            'unscheduled' => 'boolean',
            'evidence' => 'array',
            'policy_version' => 'integer',
        ];
    }
}
