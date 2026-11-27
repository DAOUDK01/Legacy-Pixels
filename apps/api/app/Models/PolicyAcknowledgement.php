<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class PolicyAcknowledgement extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'policy_acknowledgements';

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
            'version' => 'integer',
        ];
    }
}
