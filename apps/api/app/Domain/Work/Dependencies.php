<?php

namespace App\Domain\Work;

use App\Models\Task;
use App\Models\TaskDependency;
use App\Models\TaskEvent;
use Illuminate\Support\Collection;

/**
 * Task dependency graph (specification section 5): acyclic within the organization; a task may start
 * only when its blocking predecessors are accepted or cancelled, unless a manager recorded an override.
 */
final class Dependencies
{
    /** States in which a predecessor no longer blocks its successors. */
    private const RELEASED = ['APPROVED', 'COMPLETED', 'CANCELLED'];

    /** @return Collection<int,Task> predecessors that still block this task */
    public static function incompletePredecessors(Task $task): Collection
    {
        $ids = TaskDependency::query()->where('successor_id', $task->id)->orderBy('created_at')->pluck('predecessor_id');
        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Task::query()->whereIn('id', $ids)->whereNotIn('state', self::RELEASED)->orderBy('due_at')->orderBy('id')->get();
    }

    public static function hasOverride(Task $task): bool
    {
        return TaskEvent::query()->where('task_id', $task->id)->where('transition', 'dependency_override')->exists();
    }

    public static function blocked(Task $task): bool
    {
        return self::incompletePredecessors($task)->isNotEmpty() && ! self::hasOverride($task);
    }

    /**
     * Predecessor ids and the "blocked by dependencies" flag for many tasks in three queries.
     *
     * @param  iterable<Task>  $tasks
     * @return array{0:array<string,list<string>>,1:array<string,bool>} [dependencyIds by task, blocked by task]
     */
    public static function forTasks(iterable $tasks): array
    {
        $ids = [];
        foreach ($tasks as $task) {
            $ids[] = $task->id;
        }
        $deps = array_fill_keys($ids, []);
        $blocked = array_fill_keys($ids, false);
        if ($ids === []) {
            return [$deps, $blocked];
        }

        $edges = TaskDependency::query()->whereIn('successor_id', $ids)->orderBy('created_at')->orderBy('id')->get(['predecessor_id', 'successor_id']);
        foreach ($edges as $edge) {
            $deps[$edge->successor_id][] = $edge->predecessor_id;
        }
        if ($edges->isEmpty()) {
            return [$deps, $blocked];
        }

        $states = Task::query()->whereIn('id', $edges->pluck('predecessor_id')->unique()->values())->pluck('state', 'id');
        $overridden = TaskEvent::query()->whereIn('task_id', $ids)->where('transition', 'dependency_override')->pluck('task_id')->flip();
        foreach ($deps as $taskId => $predecessors) {
            foreach ($predecessors as $predecessorId) {
                $state = $states[$predecessorId] ?? null;
                if ($state !== null && ! in_array($state, self::RELEASED, true) && ! isset($overridden[$taskId])) {
                    $blocked[$taskId] = true;
                    break;
                }
            }
        }

        return [$deps, $blocked];
    }

    /**
     * True when $from (transitively) depends on $target, i.e. linking $target -> depends on -> $from
     * would close a cycle. Walks the predecessor edges breadth-first, one query per level.
     */
    public static function dependsOn(string $from, string $target): bool
    {
        $seen = [];
        $frontier = [$from];
        while ($frontier !== []) {
            if (in_array($target, $frontier, true)) {
                return true;
            }
            foreach ($frontier as $id) {
                $seen[$id] = true;
            }
            $next = TaskDependency::query()->whereIn('successor_id', $frontier)->pluck('predecessor_id')->unique()->all();
            $frontier = array_values(array_filter($next, static fn ($id) => ! isset($seen[$id])));
        }

        return false;
    }
}
