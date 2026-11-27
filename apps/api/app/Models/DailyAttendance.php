<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;

/** Materialized daily attendance summary (recomputed from events; events stay authoritative). */
class DailyAttendance extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['business_date'];

    protected $table = 'daily_attendance';

    protected array $apiHidden = ['id', 'source_revision_ids', 'computed_at', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d',
            'scheduled_start' => 'datetime',
            'scheduled_end' => 'datetime',
            'check_in' => 'datetime',
            'check_out' => 'datetime',
            'provisional_end' => 'datetime',
            'break_minutes' => 'integer',
            'scheduled_minutes' => 'integer',
            'credited_minutes' => 'integer',
            'tracked_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'provisional' => 'boolean',
            'flags' => 'array',
            'source_revision_ids' => 'array',
            'computed_at' => 'datetime',
        ];
    }

    public function toApi(): array
    {
        $row = $this->baseApi();
        $row['flags'] = $this->flags ?? [];

        return $row;
    }
}
