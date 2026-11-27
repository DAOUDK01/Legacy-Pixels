<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

/** Unknown coverage (heartbeat timeout, sequence gap...). Never converted to idle or worked time. */
class CoverageGap extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'coverage_gaps';

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
        ];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'sessionId' => $this->session_id,
            'start' => Api::ts($this->start_at),
            'end' => Api::ts($this->end_at),
            'reason' => $this->reason,
        ];
    }
}
