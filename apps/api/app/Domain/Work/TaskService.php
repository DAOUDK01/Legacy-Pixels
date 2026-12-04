<?php

namespace App\Domain\Work;

use App\Models\MediaAsset;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TaskBaselineRevision;
use App\Models\TaskDependency;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Rubric;
use App\Support\Tz;
use App\Support\Versioning;
use Illuminate\Support\Carbon;

/**
 * Task planning: creation, edits, reassignment, baseline revisions and dependency links
 * (specification sections 5 and 6). Lifecycle transitions live in TaskTransitions.
 * Call every method inside a database transaction.
 */
final class TaskService
{
    public const GENERAL_CODE = 'GENERAL';

    public const UNTITLED = 'Untitled task';

    /* ------------------------------------------------------------------ create */

    /**
     * @param  array<string,mixed>  $data  validated request body
     * @return array{id:string,state:string,version:int}
     */
    public static function create(array $data): array
    {
        Authz::require('task.manage');

        $projectId = $data['projectId'] ?? null;
        if ($projectId === null || $projectId === '') {
            // No project chosen: the task goes to the organization's "General tasks" project.
            $project = self::generalProject();
        } else {
            $project = WorkAccess::isUuid($projectId) ? Project::query()->lockForUpdate()->find($projectId) : null;
            if ($project === null || ! Authz::canSeeProject($project->id)) {
                Api::validation(['projectId' => 'Choose a project you manage.']);
            }
            if (! WorkAccess::canManageProject($project)) {
                Api::forbidden('You can only create tasks in projects you manage.');
            }
        }
        WorkAccess::ensureProjectWritable($project);

        // Every field is optional: an empty form saves an untitled draft with no due date and 0 points.
        $errors = [];
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = self::UNTITLED;
        }
        $dueAt = null;
        if (! self::blank($data['dueAt'] ?? null)) {
            $dueAt = self::instant($data['dueAt']);
            if ($dueAt === null) {
                $errors['dueAt'] = 'Enter a valid due date and time.';
            }
        }
        $points = '0.00';
        if (! self::blank($data['baselinePoints'] ?? null)) {
            $points = self::points($data['baselinePoints']);
            if ($points === null) {
                $errors['baselinePoints'] = 'Planned output points must be a number with up to 2 decimals.';
            }
        }
        $priority = self::blank($data['priority'] ?? null) ? 'MEDIUM' : $data['priority'];
        if (! in_array($priority, WorkAccess::PRIORITIES, true)) {
            $errors['priority'] = 'Choose a priority.';
        }
        $assigneeId = self::blank($data['assigneeId'] ?? null) ? null : $data['assigneeId'];
        $reviewerId = self::blank($data['reviewerId'] ?? null) ? null : $data['reviewerId'];
        if ($assigneeId !== null && WorkAccess::activeEmployee($assigneeId) === null) {
            $errors['assigneeId'] = 'Assignment to an inactive employee is rejected.';
        }
        if ($reviewerId !== null && WorkAccess::activeEmployee($reviewerId) === null) {
            $errors['reviewerId'] = 'The reviewer is not an active employee.';
        }
        $dependencyIds = array_values(array_unique($data['dependencyIds'] ?? []));
        foreach ($dependencyIds as $dependencyId) {
            $predecessor = WorkAccess::isUuid($dependencyId) ? Task::query()->find($dependencyId) : null;
            if ($predecessor === null || ! Authz::canSeeTask($predecessor)) {
                $errors['dependencyIds'] = 'Unknown predecessor task.';
                break;
            }
        }
        $checklist = self::normalizeChecklist($data['acceptanceChecklist'] ?? null);
        $estimate = ! empty($data['estimateMinutes']) ? (int) $data['estimateMinutes'] : null;
        $noEstimateReason = self::text($data['noEstimateReason'] ?? null);
        $brief = trim((string) ($data['brief'] ?? ''));
        $assignNow = ! empty($data['assignNow']);
        if ($assignNow) {
            $errors = array_merge($errors, self::assignmentErrors($assigneeId, $reviewerId));
        }
        if ($errors) {
            Api::validation($errors);
        }
        if ($assignNow) {
            $reviewerId ??= self::defaultReviewer($project, $assigneeId);
        }

        $task = Task::query()->create([
            'project_id' => $project->id,
            'title' => $title,
            'brief' => $brief,
            'acceptance_checklist' => $checklist,
            'assignee_id' => $assigneeId,
            'reviewer_id' => $reviewerId,
            'state' => 'DRAFT',
            'priority' => $priority,
            'baseline_points' => $points,
            'estimate_minutes' => $estimate,
            'no_estimate_reason' => $noEstimateReason,
            'baseline_due_at' => $dueAt,
            'due_at' => $dueAt,
            'baseline_version' => 1,
            'rubric_version' => Rubric::VERSION, // fixed for the task before assignment
            'version' => 1,
            'created_by' => Ctx::employeeId(),
        ]);
        foreach ($dependencyIds as $dependencyId) {
            TaskDependency::query()->create(['predecessor_id' => $dependencyId, 'successor_id' => $task->id, 'type' => 'BLOCKS']);
        }
        History::taskCreated($task);

        if ($assignNow) {
            $task->state = 'ASSIGNED';
            History::task($task, 'assign', 'DRAFT', 'ASSIGNED');
            Notifier::employee($task->assignee_id, 'ASSIGNMENT', "New task: {$task->title}", WorkAccess::actorName().' assigned you a task.', "/tasks/{$task->id}");
        }
        Audit::log('task.create', 'Task', $task->id, ['after' => ['title' => $task->title, 'state' => $task->state]]);

        return ['id' => $task->id, 'state' => $task->state, 'version' => $task->version];
    }

    /* ------------------------------------------------------------------ delete */

    /** Soft-delete a task (task.manage for its project). Its history, submissions and work logs are kept. */
    public static function delete(string $id, ?string $reason, ?int $expectedVersion): void
    {
        $task = WorkAccess::task($id, lock: true);
        $project = WorkAccess::projectOf($task);
        if (! WorkAccess::canManageTask($task, $project)) {
            Api::forbidden('Only the project manager can delete this task.');
        }
        Versioning::checkValue($expectedVersion, $task);

        History::task($task, 'delete', $task->state, $task->state, $reason);
        $task->delete();
        Audit::log('task.delete', 'Task', $task->id, [
            'reason' => $reason,
            'before' => ['title' => $task->title, 'state' => $task->state, 'projectId' => $task->project_id],
            'after' => ['deleted' => true],
        ]);
        unset(Ctx::get()->memo['projects']);
    }

    /* ------------------------------------------------------------------ edit / reassign / re-baseline */

    /** @param  array<string,mixed>  $data  validated request body (only the keys the client sent) */
    public static function update(string $id, array $data, ?int $expectedVersion): Task
    {
        $task = WorkAccess::task($id, lock: true);
        $project = WorkAccess::projectOf($task);
        if (! WorkAccess::canManageTask($task, $project)) {
            Api::forbidden('Only the project manager can edit this task.');
        }
        Versioning::checkValue($expectedVersion, $task);
        WorkAccess::ensureProjectWritable($project);
        if (in_array($task->state, WorkAccess::TERMINAL, true)) {
            Api::fail(409, 'INVALID_TRANSITION', 'Completed or cancelled tasks cannot be edited.', ['latest' => $task->toApi()]);
        }

        $has = static fn (string $key) => array_key_exists($key, $data);
        $reason = trim((string) ($data['reason'] ?? ''));
        $draft = $task->state === 'DRAFT';
        $errors = [];


        $newAssignee = $has('assigneeId') ? ($data['assigneeId'] ?: null) : $task->assignee_id;
        $newReviewer = $has('reviewerId') ? ($data['reviewerId'] ?: null) : $task->reviewer_id;
        $assigneeChange = $newAssignee !== $task->assignee_id;
        $reviewerChange = $newReviewer !== $task->reviewer_id;
        if ($has('assigneeId') && $newAssignee !== null && $assigneeChange && WorkAccess::activeEmployee($newAssignee) === null) {
            $errors['assigneeId'] = 'Assignment to an inactive employee is rejected.';
        }
        if ($has('reviewerId') && $newReviewer !== null && $reviewerChange && WorkAccess::activeEmployee($newReviewer) === null) {
            $errors['reviewerId'] = 'The reviewer is not an active employee.';
        }
        $newPoints = $task->baseline_points;
        if ($has('baselinePoints')) {
            $parsed = self::blank($data['baselinePoints']) ? '0.00' : self::points($data['baselinePoints']);
            if ($parsed === null) {
                $errors['baselinePoints'] = 'Enter a number with up to 2 decimals.';
            } else {
                $newPoints = $parsed;
            }
        }
        $pointsChange = $newPoints !== $task->baseline_points;
        $newDue = $task->due_at;
        if ($has('dueAt')) {
            if (self::blank($data['dueAt'])) {
                $newDue = null; // the due date is optional and may be cleared
            } else {
                $parsed = self::instant($data['dueAt']);
                if ($parsed === null) {
                    $errors['dueAt'] = 'Enter a valid due date and time.';
                } else {
                    $newDue = $parsed;
                }
            }
        }
        $dueChange = ($newDue === null) !== ($task->due_at === null) || ($newDue !== null && ! $newDue->equalTo($task->due_at));
        if ($has('priority') && ! in_array($data['priority'], WorkAccess::PRIORITIES, true)) {
            $errors['priority'] = 'Choose a priority.';
        }

        if ($pointsChange && ! $draft && $task->actual_start_at !== null && mb_strlen($reason) < 3) {
            $errors['reason'] = 'Changing planned output points after work begins requires a reason.';
        }
        if ($dueChange && ! $draft && mb_strlen($reason) < 3) {
            $errors['reason'] = 'Deadline changes require a reason.';
        }
        if (($assigneeChange || $reviewerChange) && ! $draft && mb_strlen($reason) < 3) {
            $errors['reason'] = 'Reassignment requires a reason.';
        }
        if (! $draft && $assigneeChange && $newAssignee === null) {
            $errors['assigneeId'] = 'An assigned task must keep an accountable assignee.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        $snapshot = static fn () => [
            'title' => $task->title,
            'assigneeId' => $task->assignee_id,
            'reviewerId' => $task->reviewer_id,
            'dueAt' => Api::ts($task->due_at),
            'baselinePoints' => $task->baseline_points,
            'priority' => $task->priority,
        ];
        $before = $snapshot();
        $previousAssignee = $task->assignee_id;
        $previousPoints = $task->baseline_points;
        $previousDue = $task->due_at?->copy();

        if ($has('title')) {
            $title = trim((string) ($data['title'] ?? ''));
            $task->title = $title !== '' ? $title : self::UNTITLED;
        }
        if ($has('brief')) {
            $task->brief = trim((string) ($data['brief'] ?? ''));
        }
        if ($has('acceptanceChecklist')) {
            $submitted = Submission::query()->where('task_id', $task->id)->where('state', '!=', 'DRAFT')->exists();
            if (! $draft && $submitted) {
                Api::validation(['acceptanceChecklist' => 'Acceptance criteria are frozen once work has been submitted.']);
            }
            $task->acceptance_checklist = self::normalizeChecklist($data['acceptanceChecklist']);
        }
        if ($has('priority')) {
            $task->priority = $data['priority'];
        }
        if ($has('estimateMinutes')) {
            $task->estimate_minutes = ! empty($data['estimateMinutes']) ? (int) $data['estimateMinutes'] : null;
        }
        if ($has('noEstimateReason')) {
            $task->no_estimate_reason = self::text($data['noEstimateReason']);
        }
        if ($assigneeChange) {
            $task->assignee_id = $newAssignee;
        }
        if ($reviewerChange) {
            $task->reviewer_id = $newReviewer;
        }

        // Points and re-baselined deadlines create a new baseline version once the task left Draft;
        // an operational deadline change keeps the agreed baseline and is recorded with old/new date.
        $newBaseline = false;
        if ($dueChange) {
            $task->due_at = $newDue;
            if ($draft) {
                $task->baseline_due_at = $newDue;
            } elseif (! empty($data['baselineDueChange'])) {
                $task->baseline_due_at = $newDue;
                $newBaseline = true;
            }
        }
        if ($pointsChange) {
            $task->baseline_points = $newPoints;
            $newBaseline = $newBaseline || ! $draft;
        }
        if ($newBaseline) {
            $task->baseline_version = $task->baseline_version + 1;
        }

        $transition = $assigneeChange ? 'reassign' : ($reviewerChange ? 'reassign_reviewer' : ($pointsChange || $dueChange ? 'baseline_revision' : 'edit'));
        History::task($task, $transition, $task->state, $task->state, $reason);

        if (! $draft && ($pointsChange || $dueChange || $assigneeChange)) {
            TaskBaselineRevision::query()->create([
                'task_id' => $task->id,
                'baseline_version' => $task->baseline_version,
                'points_before' => $pointsChange ? $previousPoints : null,
                'points_after' => $pointsChange ? $newPoints : null,
                'due_before' => $dueChange ? $previousDue : null,
                'due_after' => $dueChange ? $newDue : null,
                'assignee_before' => $assigneeChange ? $previousAssignee : null,
                'assignee_after' => $assigneeChange ? $newAssignee : null,
                'reason' => $reason !== '' ? $reason : 'Planned output changed before work started.',
                'approver_id' => Ctx::employeeId(),
                'effective_at' => now(),
            ]);
        }

        if ($assigneeChange && ! $draft) {
            // Prior work logs and submitted versions stay attributed to the previous assignee. An open
            // draft of theirs is frozen so they can no longer finalize it; a new draft is the new assignee's.
            self::closeDrafts($task, $previousAssignee);
            if ($task->assignee_id !== null) {
                Notifier::employee($task->assignee_id, 'ASSIGNMENT', "Task reassigned to you: {$task->title}", $reason, "/tasks/{$task->id}");
                Notifier::employee($previousAssignee, 'ASSIGNMENT', "Task reassigned: {$task->title}", 'Your prior time and submissions stay attributed to you.', "/tasks/{$task->id}");
            }
        }
        if ($reviewerChange && $task->reviewer_id !== null && $task->state === 'SUBMITTED') {
            Notifier::employee($task->reviewer_id, 'ASSIGNMENT', "Review assigned: {$task->title}", $reason, "/tasks/{$task->id}/review");
        }

        Audit::log($reviewerChange ? 'task.reviewer.reassign' : ($assigneeChange ? 'task.reassign' : 'task.update'), 'Task', $task->id, [
            'reason' => $reason !== '' ? $reason : null,
            'before' => $before,
            'after' => $snapshot(),
        ]);

        return $task;
    }

    /* ------------------------------------------------------------------ dependencies */

    public static function addDependency(string $id, mixed $predecessorId, ?int $expectedVersion): Task
    {
        // Serialize graph changes for the organization so two concurrent links cannot close a cycle.
        Organization::query()->lockForUpdate()->find(Ctx::orgId());

        $task = WorkAccess::task($id, lock: true);
        $project = WorkAccess::projectOf($task);
        if (! WorkAccess::canManageTask($task, $project)) {
            Api::forbidden('Only the project manager can change dependencies.');
        }
        Versioning::checkValue($expectedVersion, $task);
        WorkAccess::ensureProjectWritable($project);

        if ($predecessorId === $task->id) {
            Api::validation(['predecessorId' => 'A task cannot depend on itself.']);
        }
        $predecessor = WorkAccess::isUuid($predecessorId) ? Task::query()->find($predecessorId) : null;
        if ($predecessor === null || ! Authz::canSeeTask($predecessor)) {
            Api::validation(['predecessorId' => 'Unknown task.']);
        }
        if (TaskDependency::query()->where('successor_id', $task->id)->where('predecessor_id', $predecessor->id)->exists()) {
            Api::validation(['predecessorId' => 'This dependency already exists.']);
        }
        if (Dependencies::dependsOn($predecessor->id, $task->id)) {
            Api::validation(['predecessorId' => 'This would create a dependency cycle.']);
        }

        TaskDependency::query()->create(['predecessor_id' => $predecessor->id, 'successor_id' => $task->id, 'type' => 'BLOCKS']);
        History::task($task, 'dependency_add', $task->state, $task->state, "Depends on {$predecessor->title}");
        Audit::log('task.dependency.add', 'Task', $task->id, ['after' => ['predecessorId' => $predecessor->id]]);

        return $task;
    }

    public static function removeDependency(string $id, string $predecessorId, ?int $expectedVersion): Task
    {
        $task = WorkAccess::task($id, lock: true);
        $project = WorkAccess::projectOf($task);
        if (! WorkAccess::canManageTask($task, $project)) {
            Api::forbidden('Only the project manager can change dependencies.');
        }
        Versioning::checkValue($expectedVersion, $task);
        WorkAccess::ensureProjectWritable($project);

        $link = WorkAccess::isUuid($predecessorId)
            ? TaskDependency::query()->where('successor_id', $task->id)->where('predecessor_id', $predecessorId)->first()
            : null;
        if ($link === null) {
            Api::notFound('Dependency not found.');
        }
        // The link itself is structural; its history is the task event and the audit record.
        $link->delete();
        History::task($task, 'dependency_remove', $task->state, $task->state);
        Audit::log('task.dependency.remove', 'Task', $task->id, ['before' => ['predecessorId' => $predecessorId]]);

        return $task;
    }

    /* ------------------------------------------------------------------ shared rules */

    /**
     * Assignment needs an accountable assignee who is an active employee; a reviewer, when set, must
     * be active too. Brief, acceptance criteria and estimate are optional.
     *
     * @return array<string,string> field errors
     */
    public static function assignmentErrors(?string $assigneeId, ?string $reviewerId): array
    {
        $errors = [];
        if (! $assigneeId) {
            $errors['assigneeId'] = 'Choose an accountable assignee.';
        } elseif (WorkAccess::activeEmployee($assigneeId) === null) {
            $errors['assigneeId'] = 'The assignee is not an active employee.';
        }
        if ($reviewerId && WorkAccess::activeEmployee($reviewerId) === null) {
            $errors['reviewerId'] = 'The reviewer is not an active employee.';
        }

        return $errors;
    }

    /**
     * Reviewer for a task assigned without one: the project's manager, unless the manager is the
     * assignee (nobody reviews their own work) or is no longer active.
     */
    public static function defaultReviewer(?Project $project, ?string $assigneeId): ?string
    {
        $managerId = $project?->manager_id;
        if ($managerId === null || $managerId === $assigneeId || WorkAccess::activeEmployee($managerId) === null) {
            return null;
        }

        return $managerId;
    }

    /**
     * The organization's "General tasks" project (code GENERAL), created on first use with the
     * caller as manager and member. Callers who cannot manage it get the usual project error.
     */
    private static function generalProject(): Project
    {
        $project = Project::query()->where('code', self::GENERAL_CODE)->lockForUpdate()->first();
        $me = Ctx::employeeId();
        if ($project === null) {
            if ($me === null || WorkAccess::activeEmployee($me) === null) {
                Api::validation(['projectId' => 'Choose a project you manage.']);
            }
            // Serialize first use so two concurrent requests cannot both create the project.
            Organization::query()->lockForUpdate()->find(Ctx::orgId());
            $project = Project::query()->where('code', self::GENERAL_CODE)->lockForUpdate()->first();
        }
        if ($project === null) {
            $project = Project::query()->create([
                'code' => self::GENERAL_CODE,
                'name' => 'General tasks',
                'brief' => 'Tasks created without a project.',
                'manager_id' => $me,
                'state' => 'ACTIVE',
                'planned_start' => Tz::today(),
                'planned_end' => null,
                'version' => 1,
                'created_by' => $me,
            ]);
            ProjectMember::query()->create(['project_id' => $project->id, 'employee_id' => $me, 'project_role' => 'MEMBER', 'effective_from' => Tz::today()]);
            History::projectCreated($project);
            Audit::log('project.create', 'Project', $project->id, ['after' => ['code' => self::GENERAL_CODE, 'name' => $project->name]]);
            // The caller's visible-project set was computed before this project existed.
            unset(Ctx::get()->memo['projects']);

            return $project;
        }
        if (Authz::scopeOf('task.manage') !== 'organization' && ! WorkAccess::canManageProject($project)) {
            Api::validation(['projectId' => 'Choose a project you manage.']);
        }

        return $project;
    }

    /**
     * Freeze the open drafts a person holds on a task and expire uploads still in flight for them.
     * History is kept: the rows stay, attributed to their author, but can no longer be submitted.
     */
    public static function closeDrafts(Task $task, ?string $authorId): void
    {
        if ($authorId === null) {
            return;
        }
        $drafts = Submission::query()->where('task_id', $task->id)->where('state', 'DRAFT')->where('author_id', $authorId)->lockForUpdate()->get();
        foreach ($drafts as $draft) {
            self::expirePendingMedia($draft);
            $draft->forceFill(['state' => 'SUPERSEDED', 'frozen_at' => now()])->save();
        }
    }

    /** Pending upload cleanup: bytes still in flight for a draft are expired, never history-deleted. */
    public static function expirePendingMedia(Submission $draft): int
    {
        $mediaIds = SubmissionFile::query()->where('submission_id', $draft->id)->pluck('media_id');
        if ($mediaIds->isEmpty()) {
            return 0;
        }

        return MediaAsset::query()->whereIn('id', $mediaIds)->whereIn('state', MediaAsset::PENDING_STATES)
            ->update(['state' => 'EXPIRED', 'last_error' => 'The upload was cancelled because the task changed.', 'updated_at' => now()]);
    }

    /** @return list<array{id:string,label:string}> */
    public static function normalizeChecklist(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $items = [];
        foreach (array_values($raw) as $index => $entry) {
            $fallbackId = 'c'.($index + 1);
            if (is_string($entry)) {
                $item = ['id' => $fallbackId, 'label' => $entry];
            } elseif (is_array($entry)) {
                $id = isset($entry['id']) && is_scalar($entry['id']) && (string) $entry['id'] !== '' ? (string) $entry['id'] : $fallbackId;
                $item = ['id' => $id, 'label' => is_scalar($entry['label'] ?? null) ? (string) $entry['label'] : ''];
            } else {
                continue;
            }
            $item['label'] = trim($item['label']);
            if ($item['label'] !== '') {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** Planned output points as a 2-decimal string, or null when malformed. */
    public static function points(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $text = trim((string) $value);
        if (! preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/', $text, $m)) {
            return null;
        }

        return ltrim($m[1], '0') === '' ? '0.'.str_pad($m[2] ?? '', 2, '0') : ltrim($m[1], '0').'.'.str_pad($m[2] ?? '', 2, '0');
    }

    /** RFC 3339 / ISO 8601 instant in UTC, or null when missing or malformed. */
    public static function instant(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', trim($value))) {
            return null;
        }
        try {
            return Carbon::parse(trim($value), 'UTC')->utc()->startOfSecond();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
