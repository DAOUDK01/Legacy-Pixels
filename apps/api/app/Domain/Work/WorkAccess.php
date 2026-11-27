<?php

namespace App\Domain\Work;

use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Support\Str;

/**
 * Record resolution and capability checks for the delivery domain (specification sections 3, 5, 6).
 * Every controller resolves projects and tasks through this class, so a guessed id returns 404 and
 * management actions are limited to organization scope or the manager of the task's project.
 */
final class WorkAccess
{
    public const TERMINAL = ['COMPLETED', 'CANCELLED'];

    /** Accepted output: predecessors in these states no longer block their successors. */
    public const DONE = ['APPROVED', 'COMPLETED'];

    public const PRIORITIES = ['LOW', 'MEDIUM', 'HIGH', 'URGENT'];

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }

    /** Visible project or 404 (absent and invisible are indistinguishable). */
    public static function project(string $id, bool $lock = false): Project
    {
        $project = self::isUuid($id)
            ? Project::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id)
            : null;
        if ($project === null || ! Authz::canSeeProject($project->id)) {
            Api::notFound('Project not found.');
        }

        return $project;
    }

    /** Visible task or 404. Pass $lock inside a transaction to serialize transitions on the task. */
    public static function task(string $id, bool $lock = false): Task
    {
        $task = self::isUuid($id)
            ? Task::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id)
            : null;
        if ($task === null || ! Authz::canSeeTask($task)) {
            Api::notFound('Task not found.');
        }

        return $task;
    }

    public static function projectOf(Task $task): ?Project
    {
        return Project::query()->find($task->project_id);
    }

    public static function canManageProject(Project $project): bool
    {
        $scope = Authz::scopeOf('project.manage');
        if ($scope === 'organization') {
            return true;
        }
        $me = Ctx::employeeId();

        return $scope === 'team' && $me !== null && $project->manager_id === $me;
    }

    public static function canManageTask(Task $task, ?Project $project = null): bool
    {
        $scope = Authz::scopeOf('task.manage');
        if ($scope === 'organization') {
            return true;
        }
        $me = Ctx::employeeId();
        $project ??= self::projectOf($task);

        return $scope === 'team' && $me !== null && $project?->manager_id === $me;
    }

    public static function activeEmployee(mixed $id): ?Employee
    {
        if (! self::isUuid($id)) {
            return null;
        }

        return Employee::query()->where('employment_status', 'ACTIVE')->find($id);
    }

    public static function isWritable(?Project $project): bool
    {
        return $project !== null && ! in_array($project->state, ['ARCHIVED', 'CANCELLED'], true);
    }

    /** Archived projects need an explicit unarchive before modification; cancelled ones stay read-only. */
    public static function ensureProjectWritable(?Project $project): void
    {
        if ($project === null) {
            Api::notFound('Project not found.');
        }
        if ($project->state === 'ARCHIVED') {
            Api::policyBlocked('This project is archived. Unarchive it before making changes.');
        }
        if ($project->state === 'CANCELLED') {
            Api::policyBlocked('This project is cancelled.');
        }
    }

    /**
     * What the caller may do with a task. `transitions` lists the lifecycle actions that are valid for
     * the caller in the current state; POST /tasks/{id}/transitions accepts nothing else.
     *
     * @return array{isManager:bool,isAssignee:bool,isReviewer:bool,canEdit:bool,canSubmit:bool,canReview:bool,canComment:bool,canLogWork:bool,selfReviewBlocked:bool,dependencyBlocked:bool,transitions:list<string>}
     */
    public static function permissions(Task $task, ?Project $project = null): array
    {
        $me = Ctx::employeeId();
        $project ??= self::projectOf($task);
        $manager = self::canManageTask($task, $project);
        $assignee = $me !== null && $task->assignee_id === $me;
        $reviewer = $me !== null && $task->reviewer_id === $me && Authz::can('submission.review');
        $writable = self::isWritable($project);
        $state = $task->state;
        $terminal = in_array($state, self::TERMINAL, true);
        $depsBlocking = Dependencies::blocked($task);

        $transitions = [];
        if ($writable) {
            if ($state === 'DRAFT' && $manager) {
                $transitions[] = 'assign';
            }
            if ($state === 'ASSIGNED' && $assignee) {
                $transitions[] = 'start';
            }
            if ($state === 'ASSIGNED' && $manager && $depsBlocking) {
                $transitions[] = 'override_dependencies';
            }
            if (in_array($state, ['ASSIGNED', 'IN_PROGRESS'], true) && ($assignee || $manager)) {
                $transitions[] = 'block';
            }
            if ($state === 'BLOCKED' && ($assignee || $manager)) {
                $transitions[] = 'unblock';
            }
            if ($state === 'APPROVED' && $manager) {
                $transitions[] = 'complete';
            }
            if (in_array($state, self::DONE, true) && $manager) {
                $transitions[] = 'reopen';
            }
            if (! $terminal && $manager) {
                $transitions[] = 'cancel';
            }
        }

        $member = $me !== null && $project !== null && in_array($me, $project->memberIds(), true);

        return [
            'isManager' => $manager,
            'isAssignee' => $assignee,
            'isReviewer' => $reviewer,
            'canEdit' => $manager && $writable && ! $terminal,
            'canSubmit' => $assignee && $writable && in_array($state, ['IN_PROGRESS', 'REVISION_REQUESTED'], true),
            'canReview' => $reviewer && $state === 'SUBMITTED' && $task->assignee_id !== $me,
            'canComment' => $writable && ($assignee || $manager || $reviewer || $member),
            'canLogWork' => $assignee && $writable && ! $terminal,
            'selfReviewBlocked' => $task->assignee_id !== null && $task->assignee_id === $task->reviewer_id,
            'dependencyBlocked' => $depsBlocking,
            'transitions' => $transitions,
        ];
    }

    /** "IN_PROGRESS" -> "in progress" for messages. */
    public static function human(string $value): string
    {
        return strtolower(str_replace('_', ' ', $value));
    }

    public static function actorName(): string
    {
        return Ctx::employee()?->display_name ?? 'A manager';
    }
}
