<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Effective-dated, restricted compensation profile. */
class CompensationProfile extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'compensation_profiles';

    protected array $apiHidden = ['approved_by', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'base_rate' => 'decimal:4',
            'policy_version' => 'integer',
        ];
    }
}
