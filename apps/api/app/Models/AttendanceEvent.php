<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToOrganization;

/** Append-only attendance event (CHECK_IN, BREAK_START, BREAK_END, CHECK_OUT). */
class AttendanceEvent extends BaseModel
{
    use BelongsToOrganization, AppendOnly;

    protected $table = 'attendance_events';

    protected array $apiHidden = ['idempotency_key', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'received_at' => 'datetime',
            'flags' => 'array',
        ];
    }

    public function toApi(): array
    {
        $row = $this->baseApi();
        $row['flags'] = $this->flags ?? [];

        return $row;
    }
}
