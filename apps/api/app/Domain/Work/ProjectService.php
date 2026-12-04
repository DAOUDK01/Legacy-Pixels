<?php

namespace App\Domain\Work;

use App\Models\MediaAsset;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use App\Support\Versioning;

/**
 * Project lifecycle (specification section 5):
 * Draft -> Active -> On hold -> Active -> Completed -> Archived; Draft may be cancelled; Active or
 * On hold may be cancelled with a reason; Completed reopens to Active with a reason; Archived needs an
 * explicit unarchive before modification. Call every method inside a database transaction.
 */
final class ProjectService
{
    /** @return list<string> transitions a manager may request from a state */
    public static function transitionsFrom(string $state): array
    {
        $transitions = [];
        if ($state === 'DRAFT' || $state === 'ON_HOLD') {
            $transitions[] = 'activate';
        }
        if ($state === 'ACTIVE') {
            $transitions[] = 'hold';
            $transitions[] = 'complete';
        }
        if ($state === 'COMPLETED') {
            $transitions[] = 'reopen';
        }
        if ($state === 'COMPLETED' || $state === 'CANCELLED') {
            $transitions[] = 'archive';
        }
        if ($state === 'ARCHIVED') {
            $transitions[] = 'unarchive';
        }
        if (in_array($state, ['DRAFT', 'ACTIVE', 'ON_HOLD'], true)) {
            $transitions[] = 'cancel';
        }

        return $transitions;
    }

    /** @param  array<string,mixed>  $data  validated request body */
    public static function create(array $data): Project
    {
        Authz::require('project.manage');

        $errors = [];
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        if (! preg_match('/^[A-Z0-9][A-Z0-9-]{1,23}$/', $code)) {
            $errors['code'] = 'Use 2–24 letters, digits or dashes.';
        } elseif (Project::query()->where('code', $code)->exists()) {
            $errors['code'] = 'This code is already used in the organization.';
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = 'A title is required.';
        }
        $managerId = $data['managerId'] ?? null;
        if (WorkAccess::activeEmployee($managerId) === null) {
            $errors['managerId'] = 'Choose an active manager.';
        } elseif (Authz::scopeOf('project.manage') === 'team' && $managerId !== Ctx::employeeId()) {
            $errors['managerId'] = 'Team managers can only create projects they manage.';
        }
        $start = $data['plannedStart'] ?? null;
        $end = $data['plannedEnd'] ?? null;
        if (! $start) {
            $errors['plannedStart'] = 'Target start date is required.';
        }
        if ($end && $start && $end < $start) {
            $errors['plannedEnd'] = 'End date must be on or after the start date.';
        }
        $memberIds = array_values(array_unique($data['memberIds'] ?? []));
        if ($memberIds === []) {
            $errors['memberIds'] = 'Add at least one member.';
        } elseif (self::inactive($memberIds) !== []) {
            $errors['memberIds'] = 'All members must be active employees.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        $project = Project::query()->create([
            'code' => $code,
            'name' => $name,
            'brief' => self::text($data['brief'] ?? null),
            'external_reference' => self::text($data['externalReference'] ?? null),
            'manager_id' => $managerId,
            'state' => 'DRAFT',
            'planned_start' => $start,
            'planned_end' => $end,
            'version' => 1,
            'created_by' => Ctx::employeeId(),
        ]);
        $today = Tz::today();
        foreach ($memberIds as $memberId) {
            ProjectMember::query()->create(['project_id' => $project->id, 'employee_id' => $memberId, 'project_role' => 'MEMBER', 'effective_from' => $today]);
        }
        History::projectCreated($project);
        Audit::log('project.create', 'Project', $project->id, ['after' => ['code' => $code, 'name' => $name]]);
        // The caller's visible-project set was computed before this project existed.
        unset(Ctx::get()->memo['projects']);

        return $project;
    }

    /** @param  array<string,mixed>  $data  validated request body (only the keys the client sent) */
    public static function update(string $id, array $data, ?int $expectedVersion): Project
    {
        $project = WorkAccess::project($id, lock: true);
        if (! WorkAccess::canManageProject($project)) {
            Api::forbidden('Only the project manager can edit this project.');
        }
        Versioning::checkValue($expectedVersion, $project);
        WorkAccess::ensureProjectWritable($project);

        $has = static fn (string $key) => array_key_exists($key, $data);
        $currentMembers = $project->memberIds();
        $errors = [];
        if ($has('name') && trim((string) $data['name']) === '') {
            $errors['name'] = 'A title is required.';
        }
        if ($has('managerId') && WorkAccess::activeEmployee($data['managerId']) === null) {
            $errors['managerId'] = 'Choose an active manager.';
        }
        $start = $has('plannedStart') && $data['plannedStart'] ? $data['plannedStart'] : $project->planned_start->toDateString();
        // The target end is optional: omitted keeps the current one, an empty value clears it.
        $end = $has('plannedEnd') ? ($data['plannedEnd'] ?: null) : $project->planned_end?->toDateString();
        if ($end !== null && $end < $start) {
            $errors['plannedEnd'] = 'End date must be on or after the start date.';
        }
        $memberIds = null;
        if ($has('memberIds')) {
            $memberIds = array_values(array_unique($data['memberIds'] ?? []));
            if ($memberIds === []) {
                $errors['memberIds'] = 'Add at least one member.';
            } elseif (self::inactive(array_values(array_diff($memberIds, $currentMembers))) !== []) {
                $errors['memberIds'] = 'All members must be active employees.';
            }
        }
        if ($errors) {
            Api::validation($errors);
        }

        $snapshot = static fn (array $members) => [
            'name' => $project->name,
            'managerId' => $project->manager_id,
            'plannedStart' => $project->planned_start->toDateString(),
            'plannedEnd' => $project->planned_end?->toDateString(),
            'memberIds' => $members,
        ];
        $before = $snapshot($currentMembers);

        if ($has('name')) {
            $project->name = trim((string) $data['name']);
        }
        if ($has('brief')) {
            $project->brief = self::text($data['brief']);
        }
        if ($has('externalReference')) {
            $project->external_reference = self::text($data['externalReference']);
        }
        if ($has('managerId')) {
            $project->manager_id = $data['managerId'];
        }
        $project->planned_start = $start;
        $project->planned_end = $end;

        if ($memberIds !== null) {
            // Memberships are effective-dated: leaving a project ends the membership, it is not deleted.
            $removed = array_values(array_diff($currentMembers, $memberIds));
            if ($removed !== []) {
                ProjectMember::query()->where('project_id', $project->id)->whereIn('employee_id', $removed)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString()))
                    ->update(['effective_to' => now()->subDay()->toDateString(), 'updated_at' => now()]);
            }
            $today = Tz::today();
            foreach (array_diff($memberIds, $currentMembers) as $memberId) {
                ProjectMember::query()->create(['project_id' => $project->id, 'employee_id' => $memberId, 'project_role' => 'MEMBER', 'effective_from' => $today]);
            }
        }

        History::project($project, 'update', $project->state, $project->state);
        Audit::log('project.update', 'Project', $project->id, ['before' => $before, 'after' => $snapshot($project->memberIds())]);
        unset(Ctx::get()->memo['projects']);

        return $project;
    }

    public static function transition(string $id, string $action, string $reason, ?int $expectedVersion): Project
    {
        $project = WorkAccess::project($id, lock: true);
        if (! WorkAccess::canManageProject($project)) {
            Api::forbidden('Only the project manager can change project state.');
        }
        Versioning::checkValue($expectedVersion, $project);

        $from = $project->state;
        $bad = static fn () => Api::fail(409, 'INVALID_TRANSITION', "Cannot $action a project that is ".WorkAccess::human($from).'.', ['latest' => $project->toApi()]);
        $needReason = static function () use ($reason): void {
            if (mb_strlen($reason) < 3) {
                Api::validation(['reason' => 'A reason is required.'], 'A reason is required for this change.');
            }
        };

        switch ($action) {
            case 'activate':
                if (! in_array($from, ['DRAFT', 'ON_HOLD'], true)) {
                    $bad();
                }
                $project->state = 'ACTIVE';
                break;
            case 'hold':
                if ($from !== 'ACTIVE') {
                    $bad();
                }
                $needReason();
                $project->state = 'ON_HOLD';
                break;
            case 'complete':
                if ($from !== 'ACTIVE') {
                    $bad();
                }
                self::ensureCompletable($project);
                $project->state = 'COMPLETED';
                break;
            case 'reopen':
                if ($from !== 'COMPLETED') {
                    $bad();
                }
                $needReason();
                $project->state = 'ACTIVE';
                break;
            case 'archive':
                if (! in_array($from, ['COMPLETED', 'CANCELLED'], true)) {
                    $bad();
                }
                $project->state_before_archive = $from;
                $project->state = 'ARCHIVED';
                $project->archived_at = now();
                break;
            case 'unarchive':
                if ($from !== 'ARCHIVED') {
                    $bad();
                }
                $needReason();
                $project->state = $project->state_before_archive ?? 'COMPLETED';
                $project->state_before_archive = null;
                $project->archived_at = null;
                break;
            case 'cancel':
                if (! in_array($from, ['DRAFT', 'ACTIVE', 'ON_HOLD'], true)) {
                    $bad();
                }
                if ($from !== 'DRAFT') {
                    $needReason();
                }
                $project->state = 'CANCELLED';
                break;
            default:
                Api::fail(400, 'VALIDATION_ERROR', 'Unknown transition.');
        }

        History::project($project, $action, $from, $project->state, $reason);
        Audit::log("project.$action", 'Project', $project->id, [
            'reason' => $reason !== '' ? $reason : null,
            'before' => ['state' => $from],
            'after' => ['state' => $project->state],
        ]);

        return $project;
    }

    /**
     * Soft-delete a project and its tasks (organization scope or the project's manager). History rows,
     * submissions, work logs and payroll keep resolving them by id; lists and pickers no longer show them.
     */
    public static function delete(string $id, ?string $reason, ?int $expectedVersion): void
    {
        $project = WorkAccess::project($id, lock: true);
        if (! WorkAccess::canManageProject($project)) {
            Api::forbidden('Only the project manager can delete this project.');
        }
        Versioning::checkValue($expectedVersion, $project);

        $tasks = Task::query()->where('project_id', $project->id)->lockForUpdate()->get();
        foreach ($tasks as $task) {
            History::task($task, 'delete', $task->state, $task->state, $reason ?? 'Project deleted');
            $task->delete();
        }
        History::project($project, 'delete', $project->state, $project->state, $reason);
        $project->delete();
        Audit::log('project.delete', 'Project', $project->id, [
            'reason' => $reason,
            'before' => ['code' => $project->code, 'name' => $project->name, 'state' => $project->state],
            'after' => ['deleted' => true, 'tasksDeleted' => $tasks->count()],
        ]);
        unset(Ctx::get()->memo['projects']);
    }

    /**
     * Completion requires every task completed or explicitly cancelled, no pending reviews and no
     * transfers still in flight for draft submissions.
     */
    private static function ensureCompletable(Project $project): void
    {
        $tasks = Task::query()->where('project_id', $project->id)->lockForUpdate()->get(['id', 'state']);
        $open = $tasks->whereNotIn('state', WorkAccess::TERMINAL)->count();
        $pendingReviews = $tasks->where('state', 'SUBMITTED')->count();

        $pendingTransfers = 0;
        if ($tasks->isNotEmpty()) {
            $draftIds = Submission::query()->whereIn('task_id', $tasks->pluck('id'))->where('state', 'DRAFT')->pluck('id');
            if ($draftIds->isNotEmpty()) {
                $mediaIds = SubmissionFile::query()->whereIn('submission_id', $draftIds)->pluck('media_id');
                $pendingTransfers = MediaAsset::query()->whereIn('id', $mediaIds)->whereIn('state', MediaAsset::PENDING_STATES)->count();
            }
        }

        if ($open > 0 || $pendingReviews > 0 || $pendingTransfers > 0) {
            Api::policyBlocked("Completion is blocked: $open task(s) not completed or cancelled, $pendingReviews pending review(s), $pendingTransfers pending transfer(s).");
        }
    }

    /** @return list<string> ids that are not active employees of this organization */
    private static function inactive(array $employeeIds): array
    {
        return array_values(array_filter($employeeIds, static fn ($id) => WorkAccess::activeEmployee($id) === null));
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
