<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class EmployeeDocument extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'employee_documents';

    protected array $apiHidden = ['media_id', 'employee_id', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'uploaded_at' => 'datetime',
        ];
    }
}
