<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class SubmissionFile extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'submission_files';

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
        ];
    }
}
