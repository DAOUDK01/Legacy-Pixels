<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollLine extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'payroll_lines';

    protected function casts(): array
    {
        return [
            'wage_snapshot' => 'array',
            'attendance_snapshot' => 'array',
            'scheduled_minutes' => 'integer',
            'payable_minutes' => 'integer',
            'gross' => 'decimal:2',
            'deductions' => 'decimal:2',
            'net' => 'decimal:2',
            'exceptions' => 'array',
        ];
    }

    public function components(): HasMany
    {
        return $this->hasMany(PayComponent::class, 'line_id')->orderBy('created_at')->orderBy('id');
    }

    public function toApi(): array
    {
        return array_filter([
            'id' => $this->id,
            'runId' => $this->run_id,
            'employeeId' => $this->employee_id,
            'compensationProfileId' => $this->compensation_profile_id,
            'scheduledMinutes' => (int) $this->scheduled_minutes,
            'payableMinutes' => (int) $this->payable_minutes,
            'components' => $this->components()->get()->map(fn (PayComponent $c) => $c->toApi())->all(),
            'gross' => $this->gross,
            'deductions' => $this->deductions,
            'net' => $this->net,
            'exceptions' => $this->exceptions ?? [],
        ], static fn ($v) => $v !== null);
    }
}
