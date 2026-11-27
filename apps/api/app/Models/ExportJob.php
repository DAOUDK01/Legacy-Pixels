<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class ExportJob extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'export_jobs';

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'expires_at' => 'datetime',
            'row_count' => 'integer',
        ];
    }
}
