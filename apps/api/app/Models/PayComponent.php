<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Pay line component with proposer, approver and evidence. Amount is positive; the category gives the sign. */
class PayComponent extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'pay_components';

    protected array $apiHidden = ['decision_reason', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'unit_rate' => 'decimal:2',
        ];
    }
}
