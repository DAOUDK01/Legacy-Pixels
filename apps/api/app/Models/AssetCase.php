<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class AssetCase extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'asset_cases';

    protected array $apiHidden = ['organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
        ];
    }
}
