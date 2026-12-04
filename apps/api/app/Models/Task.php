<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Task with one accountable assignee. State changes go through validated transitions only. */
class Task extends BaseModel
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'tasks';

    protected array $apiHidden = ['created_by', 'credit_disposition'];

    protected function casts(): array
    {
        return [
            'acceptance_checklist' => 'array',
            'blocker' => 'array',
            'baseline_points' => 'decimal:2',
            'estimate_minutes' => 'integer',
            'baseline_due_at' => 'datetime',
            'due_at' => 'datetime',
            'actual_start_at' => 'datetime',
            'baseline_version' => 'integer',
            'rubric_version' => 'integer',
            'version' => 'integer',
        ];
    }

    public const OPEN_STATES = ['ASSIGNED', 'IN_PROGRESS', 'REVISION_REQUESTED', 'BLOCKED'];

    public const TERMINAL_STATES = ['COMPLETED', 'CANCELLED'];

    /** Order by due date with undated tasks last (NULLs sort first in ascending order otherwise). */
    public function scopeOrderByDue(Builder $query): Builder
    {
        return $query->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')->orderBy('due_at');
    }

    /** A task is overdue only when it has a due date in the past; an undated task never is. */
    public function isOverdueAt(\DateTimeInterface $now): bool
    {
        return $this->due_at !== null && $this->due_at->lt($now);
    }

    /** @return list<string> predecessor task ids */
    public function dependencyIds(): array
    {
        return TaskDependency::query()->where('successor_id', $this->id)->orderBy('created_at')->pluck('predecessor_id')->all();
    }

    public function toApi(): array
    {
        $row = $this->baseApi();
        $row['acceptanceChecklist'] = $this->acceptance_checklist ?? [];
        $row['brief'] = $this->brief ?? '';
        $row['dependencyIds'] = $this->dependencyIds();

        return $row;
    }

    /** toApi() for callers that already bulk-loaded predecessor ids (avoids N+1 on lists). */
    public function toApiWith(array $dependencyIds): array
    {
        $row = $this->baseApi();
        $row['acceptanceChecklist'] = $this->acceptance_checklist ?? [];
        $row['brief'] = $this->brief ?? '';
        $row['dependencyIds'] = array_values($dependencyIds);

        return $row;
    }
}
