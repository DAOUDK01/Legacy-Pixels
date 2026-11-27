<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Score snapshot with component inputs. For coaching and review only; never changes wages. */
class ScoreSnapshot extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'score_snapshots';

    protected array $apiHidden = ['policy_version', 'organization_id', 'created_at', 'updated_at'];

    protected array $apiNullable = ['weighted_score'];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'components' => 'array',
            'coverage_weight' => 'float',
            'weighted_score' => 'float',
            'formula_version' => 'integer',
            'policy_version' => 'integer',
            'computed_at' => 'datetime',
            'override' => 'array',
        ];
    }

    /**
     * The override column also keeps the evidence reference and a copy of the original calculation;
     * clients only receive the contract fields { score, reason, by, at }.
     */
    public function toApi(): array
    {
        $row = $this->baseApi();
        $row['components'] = array_values($this->components ?? []);
        if (is_array($this->override)) {
            $row['override'] = array_intersect_key($this->override, array_flip(['score', 'reason', 'by', 'at']));
        }

        return $row;
    }
}
