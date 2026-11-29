<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Effective-dated shift template in an IANA timezone; may cross midnight. */
class ShiftTemplate extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates, SoftDeletes;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['effective_from', 'effective_to'];

    protected $table = 'shift_templates';

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'paid_break_minutes' => 'integer',
            'unpaid_break_minutes' => 'integer',
            'grace_minutes' => 'integer',
            'policy_version' => 'integer',
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'version' => 'integer',
        ];
    }

    /** @return list<string> teams currently assigned to this template */
    public function assignedTeamIds(): array
    {
        $today = now()->toDateString();

        return ShiftAssignment::query()
            ->where('shift_template_id', $this->id)->whereNotNull('team_id')
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderBy('created_at')->pluck('team_id')->unique()->values()->all();
    }

    public function toApi(): array
    {
        return $this->baseApi() + ['assignedTeamIds' => $this->assignedTeamIds()];
    }
}
