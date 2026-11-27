<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Output credit: at most one active credit per task baseline (unique index). */
class ApprovalCredit extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'approval_credits';

    protected function casts(): array
    {
        return [
            'points' => 'decimal:2',
            'credited_at' => 'datetime',
            'reversed_at' => 'datetime',
            'baseline_version' => 'integer',
        ];
    }
}
