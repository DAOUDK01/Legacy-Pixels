<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Reviewer decision on one exact submission version; never overwritten. */
class ReviewDecision extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'review_decisions';

    protected array $apiHidden = ['organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'rejected' => 'boolean',
            'checklist' => 'array',
            'rubric_scores' => 'array',
            'rubric_comments' => 'array',
            'weighted_quality' => 'decimal:2',
            'decided_at' => 'datetime',
            'rubric_version' => 'integer',
        ];
    }
}
