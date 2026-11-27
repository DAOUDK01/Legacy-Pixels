<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

/** Payroll run revision. Locked inputs and approvals are immutable; reopening creates a new revision. */
class PayrollRun extends BaseModel
{
    use BelongsToOrganization;

    public const EDITABLE_STATES = ['DRAFT', 'UNDER_REVIEW'];

    public const LOCKED_STATES = ['LOCKED', 'EXPORTED', 'PAID'];

    protected $table = 'payroll_runs';

    protected function casts(): array
    {
        return [
            'totals' => 'array',
            'owner_exceptions' => 'array',
            'locked_at' => 'datetime',
            'exported_at' => 'datetime',
            'paid_at' => 'datetime',
            'superseded_at' => 'datetime',
            'revision' => 'integer',
            'version' => 'integer',
        ];
    }

    /** Lines can change only before the owner approval locks the run. */
    public function isEditable(): bool
    {
        return in_array($this->state, self::EDITABLE_STATES, true);
    }

    /** A reopened revision is preserved unchanged and replaced by the revision created from it. */
    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /** Id of the revision that replaced this one after an owner reopen. */
    public function supersededById(): ?string
    {
        return $this->isSuperseded() ? static::query()->where('reopened_from_id', $this->id)->orderByDesc('revision')->value('id') : null;
    }

    /** True when an explicit exception was recorded for this employee's own payroll line (section 3). */
    public function hasOwnerException(string $employeeId): bool
    {
        foreach ($this->owner_exceptions ?? [] as $exception) {
            if (($exception['employeeId'] ?? null) === $employeeId) {
                return true;
            }
        }

        return false;
    }

    public function toApi(): array
    {
        return array_filter([
            'id' => $this->id,
            'periodId' => $this->period_id,
            'revision' => (int) $this->revision,
            'state' => $this->state,
            'preparedBy' => $this->prepared_by,
            'inputHash' => $this->input_hash,
            'totals' => $this->totals,
            'lockedAt' => Api::ts($this->locked_at),
            'exportedAt' => Api::ts($this->exported_at),
            'paidAt' => Api::ts($this->paid_at),
            'paymentReference' => $this->payment_reference,
            'version' => (int) $this->version,
            'approvals' => PayrollApproval::query()->where('run_id', $this->id)->orderBy('approved_at')->get()->map(fn (PayrollApproval $a) => $a->toSummary())->all(),
            'exports' => PayrollExport::query()->where('run_id', $this->id)->orderBy('exported_at')->get()->map(fn (PayrollExport $e) => $e->toSummary())->all(),
            'createdAt' => Api::ts($this->created_at),
            'ownerExceptions' => $this->owner_exceptions,
            'reopenedFrom' => $this->reopened_from_id,
            'reopenReason' => $this->reopen_reason,
            'supersededBy' => $this->supersededById(),
        ], static fn ($v) => $v !== null);
    }
}
