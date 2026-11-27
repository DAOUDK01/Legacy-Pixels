<?php

namespace App\Domain\Work;

use App\Models\Project;
use App\Models\ProjectEvent;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Support\Ctx;
use App\Support\Versioning;

/**
 * Append-only transition history (specification section 6): every transition is persisted with actor,
 * before/after state, reason, timestamp and the resulting version. Call inside the mutation's
 * transaction, after the aggregate's new state has been set.
 */
final class History
{
    /** Bump the task version, save the task and append the event describing the change. */
    public static function task(Task $task, string $transition, ?string $from, string $to, ?string $reason = null): TaskEvent
    {
        Versioning::bump($task);
        $task->save();

        return self::taskEvent($task, $transition, $from, $to, $reason);
    }

    /** Event for a freshly created task (version 1, nothing to bump). */
    public static function taskCreated(Task $task): TaskEvent
    {
        return self::taskEvent($task, 'create', null, $task->state, null);
    }

    /** Bump the project version, save the project and append the event describing the change. */
    public static function project(Project $project, string $transition, ?string $from, string $to, ?string $reason = null): ProjectEvent
    {
        Versioning::bump($project);
        $project->save();

        return self::projectEvent($project, $transition, $from, $to, $reason);
    }

    public static function projectCreated(Project $project): ProjectEvent
    {
        return self::projectEvent($project, 'create', null, $project->state, null);
    }

    private static function taskEvent(Task $task, string $transition, ?string $from, string $to, ?string $reason): TaskEvent
    {
        return TaskEvent::query()->create([
            'task_id' => $task->id,
            'transition' => $transition,
            'actor_id' => Ctx::employeeId(),
            'from_state' => $from,
            'to_state' => $to,
            'reason' => $reason !== null && $reason !== '' ? $reason : null,
            'occurred_at' => now(),
            'resulting_version' => $task->version,
        ]);
    }

    private static function projectEvent(Project $project, string $transition, ?string $from, string $to, ?string $reason): ProjectEvent
    {
        return ProjectEvent::query()->create([
            'project_id' => $project->id,
            'transition' => $transition,
            'actor_id' => Ctx::employeeId(),
            'from_state' => $from,
            'to_state' => $to,
            'reason' => $reason !== null && $reason !== '' ? $reason : null,
            'occurred_at' => now(),
            'resulting_version' => $project->version,
        ]);
    }
}
