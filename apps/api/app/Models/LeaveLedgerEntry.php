<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;

/** Append-only leave ledger entry; a balance is always the sum of deltas. */
class LeaveLedgerEntry extends BaseModel
{
    use BelongsToOrganization, AppendOnly, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['effective_date'];

    protected $table = 'leave_ledger';

    protected array $apiHidden = ['created_by', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'delta_minutes' => 'integer',
            'effective_date' => 'date:Y-m-d',
            'policy_version' => 'integer',
        ];
    }
}
