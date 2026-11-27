<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class AssetAssignment extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'asset_assignments';

    protected array $apiHidden = ['issued_by', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'returned_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }
}
