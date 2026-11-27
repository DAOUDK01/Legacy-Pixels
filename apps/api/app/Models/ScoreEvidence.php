<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class ScoreEvidence extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'score_evidence';

    protected function casts(): array
    {
        return [
            'numerator' => 'float',
            'denominator' => 'float',
            'source_version' => 'integer',
        ];
    }
}
