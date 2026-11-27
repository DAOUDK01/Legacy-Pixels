<?php

namespace App\Models;

use App\Domain\Workforce\Concerns\StoresPlainDates;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

/** Leave request. The note and documents are restricted to HR and the employee. */
class LeaveRequest extends BaseModel
{
    use BelongsToOrganization, StoresPlainDates;

    /** DATE columns kept as plain YYYY-MM-DD text (see StoresPlainDates). */
    public const PLAIN_DATES = ['start_date', 'end_date'];

    protected $table = 'leave_requests';

    protected array $apiHidden = ['manager_decision_by', 'manager_decision', 'manager_decision_at', 'manager_decision_reason', 'hr_decision_by', 'hr_decision', 'hr_decision_at', 'hr_decision_reason', 'document_media_id', 'organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'partial_minutes' => 'integer',
            'requested_minutes' => 'integer',
            'has_document' => 'boolean',
            'manager_decision_at' => 'datetime',
            'hr_decision_at' => 'datetime',
        ];
    }

    /** @param bool $includeNote pass false for viewers who may only see availability */
    public function toApi(bool $includeNote = true): array
    {
        $row = $this->baseApi();
        if (! $includeNote) {
            unset($row['note']);
        }
        if ($this->manager_decision) {
            $row['managerDecision'] = array_filter([
                'by' => $this->manager_decision_by,
                'decision' => $this->manager_decision,
                'at' => Api::ts($this->manager_decision_at),
                'reason' => $this->manager_decision_reason,
            ], static fn ($v) => $v !== null);
        }
        if ($this->hr_decision) {
            $row['hrDecision'] = array_filter([
                'by' => $this->hr_decision_by,
                'decision' => $this->hr_decision,
                'at' => Api::ts($this->hr_decision_at),
                'reason' => $this->hr_decision_reason,
            ], static fn ($v) => $v !== null);
        }

        return $row;
    }
}
