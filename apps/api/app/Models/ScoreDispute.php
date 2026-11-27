<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class ScoreDispute extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'score_disputes';

    protected array $apiHidden = ['reviewer_id', 'resolved_at', 'organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }
}
