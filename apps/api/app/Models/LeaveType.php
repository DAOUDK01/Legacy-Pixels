<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class LeaveType extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'leave_types';

    protected array $apiHidden = ['organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'allow_negative' => 'boolean',
            'requires_document' => 'boolean',
            'paid' => 'boolean',
        ];
    }
}
