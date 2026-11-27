<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class AssetEvent extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'asset_events';

    public $timestamps = false;

    protected array $apiHidden = ['organization_id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
        ];
    }
}
