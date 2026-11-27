<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class WorkLog extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'work_logs';

    protected array $apiHidden = ['organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d',
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'duration_minutes' => 'integer',
            'approved_minutes' => 'integer',
        ];
    }
}
