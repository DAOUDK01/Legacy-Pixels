<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Delivery project. A descriptive external reference is allowed; there is no CRM. */
class Project extends BaseModel
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'projects';

    protected array $apiHidden = ['state_before_archive', 'created_by'];

    protected function casts(): array
    {
        return [
            'planned_start' => 'date:Y-m-d',
            'planned_end' => 'date:Y-m-d',
            'archived_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return list<string> employee ids with an active project membership */
    public function memberIds(): array
    {
        $today = now()->toDateString();

        return ProjectMember::query()
            ->where('project_id', $this->id)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderBy('created_at')->pluck('employee_id')->unique()->values()->all();
    }

    /** @return array{total:int,completed:int} */
    public function taskCounts(): array
    {
        return [
            'total' => Task::query()->where('project_id', $this->id)->count(),
            'completed' => Task::query()->where('project_id', $this->id)->whereIn('state', ['APPROVED', 'COMPLETED'])->count(),
        ];
    }

    public function toApi(): array
    {
        return $this->baseApi() + ['memberIds' => $this->memberIds(), 'taskCounts' => $this->taskCounts()];
    }

    /** toApi() for callers that already bulk-loaded members and task counts (avoids N+1 on lists). */
    public function toApiWith(array $memberIds, array $taskCounts): array
    {
        return $this->baseApi() + ['memberIds' => array_values($memberIds), 'taskCounts' => $taskCounts];
    }
}
