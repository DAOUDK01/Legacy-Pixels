<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

/** Owner approval of an exact batch hash; immutable. */
class PayrollApproval extends BaseModel
{
    use BelongsToOrganization, AppendOnly;

    protected $table = 'payroll_approvals';

    protected function casts(): array
    {
        return [
            'totals' => 'array',
            'auth_time' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /** Approval reference as it appears on runs and payslips. */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'ownerId' => $this->owner_id,
            'inputHash' => $this->input_hash,
            'approvedAt' => Api::ts($this->approved_at),
            'reason' => $this->reason,
        ];
    }
}
