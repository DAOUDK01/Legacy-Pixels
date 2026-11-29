<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Team with a managing employee. Members come from effective-dated memberships. */
class Team extends BaseModel
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'teams';

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }

    /** @return list<string> employee ids with an active membership */
    public function memberIds(): array
    {
        $today = now()->toDateString();

        return TeamMembership::query()
            ->where('team_id', $this->id)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderBy('created_at')->pluck('employee_id')->unique()->values()->all();
    }

    public function toApi(): array
    {
        return $this->baseApi() + ['memberIds' => $this->memberIds()];
    }
}
