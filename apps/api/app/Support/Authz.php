<?php

namespace App\Support;

use App\Models\CapabilityGrant;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\RoleAssignment;
use App\Models\RolePermission;
use App\Models\Task;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Server-side authorization (specification section 3): role permissions combined with organization,
 * team, project membership and employee ownership. Deny by default. A guessed UUID never bypasses
 * these checks because every controller resolves records through them.
 */
final class Authz
{
    private const SCOPES = ['organization', 'team', 'project', 'self'];

    /* ------------------------------------------------------------ roles & permissions */

    /** Roles currently in effect for the user (effective-dated assignments). @return list<string> */
    public static function rolesForUser(User $user): array
    {
        $today = now()->toDateString();

        return RoleAssignment::query()
            ->withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->pluck('role')->unique()->values()->all();
    }

    /** Permissions from roles plus explicit, time-boxed capability grants. @return list<string> */
    public static function permissionsFor(User $user, array $roles): array
    {
        $today = now()->toDateString();
        $fromRoles = $roles === [] ? [] : RolePermission::query()->whereIn('role', $roles)->pluck('permission')->all();
        $grants = CapabilityGrant::query()
            ->withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->pluck('permission')->all();

        return array_values(array_unique(array_merge($fromRoles, $grants)));
    }

    /** Active users holding a role (for role-wide notifications and separation-of-duty checks). */
    public static function usersWithRole(string $role): Collection
    {
        $today = now()->toDateString();
        $ids = RoleAssignment::query()
            ->where('role', $role)
            ->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->pluck('user_id')->unique();

        return User::query()->whereIn('id', $ids)->where('status', 'ACTIVE')->get();
    }

    /**
     * `can('payroll.approve')` matches any scope; `can('payroll.approve:organization')` is exact.
     */
    public static function can(string $permission, ?array $permissions = null): bool
    {
        $permissions ??= Ctx::get()->permissions;
        if (str_contains($permission, ':')) {
            return in_array($permission, $permissions, true);
        }
        foreach ($permissions as $p) {
            if (explode(':', $p)[0] === $permission) {
                return true;
            }
        }

        return false;
    }

    public static function hasRole(string $role): bool
    {
        return in_array($role, Ctx::get()->roles, true);
    }

    /** 403 FORBIDDEN unless the caller holds the permission. */
    public static function require(string $permission, ?string $message = null): void
    {
        if (! self::can($permission)) {
            Api::forbidden($message ?? 'You do not have permission to perform this action.');
        }
    }

    /** Require at least one of the permissions. */
    public static function requireAny(array $permissions): void
    {
        foreach ($permissions as $p) {
            if (self::can($p)) {
                return;
            }
        }
        Api::forbidden();
    }

    /** Broadest scope the caller holds for an action: organization > team > project > self. */
    public static function scopeOf(string $action): ?string
    {
        $permissions = Ctx::get()->permissions;
        foreach (self::SCOPES as $scope) {
            if (in_array("$action:$scope", $permissions, true)) {
                return $scope;
            }
        }

        return null;
    }

    /* ------------------------------------------------------------ employee visibility */

    /**
     * Employee ids the caller may see for an action: 'all' for organization scope, otherwise a list
     * (self, plus managed team members for team scope). Empty list = nothing visible.
     *
     * @return 'all'|list<string>
     */
    public static function visibleEmployees(string $action): string|array
    {
        $ctx = Ctx::get();

        return $ctx->memo["emp:$action"] ??= (function () use ($ctx, $action) {
            $scope = self::scopeOf($action);
            if ($scope === 'organization') {
                return 'all';
            }
            $ids = [];
            $me = $ctx->employee?->id;
            if ($me !== null) {
                if ($scope !== null) {
                    $ids[$me] = true;
                }
                if ($scope === 'team') {
                    foreach (self::managedEmployeeIds($me) as $id) {
                        $ids[$id] = true;
                    }
                }
                if (self::can("$action:self")) {
                    $ids[$me] = true;
                }
            }

            return array_keys($ids);
        })();
    }

    /** Employees in teams the given employee manages, plus direct reports. @return list<string> */
    public static function managedEmployeeIds(string $managerEmployeeId): array
    {
        $ctx = Ctx::get();

        return $ctx->memo["managed:$managerEmployeeId"] ??= (function () use ($managerEmployeeId) {
            $today = now()->toDateString();
            $teamIds = Team::query()->where('manager_employee_id', $managerEmployeeId)->pluck('id');
            $viaMembership = TeamMembership::query()
                ->whereIn('team_id', $teamIds)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
                ->pluck('employee_id');
            $reports = Employee::query()->where('manager_id', $managerEmployeeId)->pluck('id');

            return $viaMembership->merge($reports)->unique()->values()->all();
        })();
    }

    public static function canSeeEmployee(string $action, ?string $employeeId): bool
    {
        if ($employeeId === null) {
            return false;
        }
        $visible = self::visibleEmployees($action);

        return $visible === 'all' || in_array($employeeId, $visible, true);
    }

    /** Constrain a query to employees visible for an action. */
    public static function scopeToEmployees(Builder $query, string $action, string $column = 'employee_id'): Builder
    {
        $visible = self::visibleEmployees($action);

        return $visible === 'all' ? $query : $query->whereIn($column, $visible);
    }

    /** True when $employeeId is the caller. */
    public static function isSelf(?string $employeeId): bool
    {
        return $employeeId !== null && $employeeId === Ctx::employeeId();
    }

    /* ------------------------------------------------------------ project & task visibility */

    /**
     * Projects visible to the caller: organization scope, managed or member projects, projects with
     * managed team members (team scope), and projects of tasks the caller is assigned to or reviews.
     *
     * @return 'all'|list<string>
     */
    public static function visibleProjectIds(): string|array
    {
        $ctx = Ctx::get();

        return $ctx->memo['projects'] ??= (function () use ($ctx) {
            $scope = self::scopeOf('project.read');
            if ($scope === 'organization') {
                return 'all';
            }
            $me = $ctx->employee?->id;
            if ($me === null) {
                return [];
            }
            $ids = Project::query()->where('manager_id', $me)->pluck('id')
                ->merge(self::activeProjectMembers()->where('employee_id', $me)->pluck('project_id'));
            if ($scope === 'team') {
                $team = self::visibleEmployees('task.read');
                if ($team !== 'all' && $team !== []) {
                    $ids = $ids->merge(self::activeProjectMembers()->whereIn('employee_id', $team)->pluck('project_id'));
                }
            }
            $ids = $ids->merge(Task::query()->where(fn ($q) => $q->where('assignee_id', $me)->orWhere('reviewer_id', $me))->pluck('project_id'));

            return $ids->unique()->values()->all();
        })();
    }

    private static function activeProjectMembers(): Builder
    {
        $today = now()->toDateString();

        return ProjectMember::query()->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today));
    }

    public static function canSeeProject(string $projectId): bool
    {
        $visible = self::visibleProjectIds();

        return $visible === 'all' || in_array($projectId, $visible, true);
    }

    public static function canSeeTask(Task $task): bool
    {
        $scope = self::scopeOf('task.read');
        if ($scope === 'organization') {
            return true;
        }
        $me = Ctx::employeeId();
        if ($me === null) {
            return false;
        }
        if ($task->assignee_id === $me || $task->reviewer_id === $me) {
            return true;
        }
        $project = Project::query()->find($task->project_id);
        if ($project?->manager_id === $me) {
            return true;
        }
        if ($scope === 'team') {
            $team = self::visibleEmployees('task.read');
            if ($team !== 'all') {
                if ($task->assignee_id !== null && in_array($task->assignee_id, $team, true)) {
                    return true;
                }
                if ($project && self::activeProjectMembers()->where('project_id', $project->id)->whereIn('employee_id', $team)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Constrain a task query to tasks the caller may see. */
    public static function scopeToVisibleTasks(Builder $query): Builder
    {
        $scope = self::scopeOf('task.read');
        if ($scope === 'organization') {
            return $query;
        }
        $me = Ctx::employeeId();
        if ($me === null) {
            return $query->whereRaw('1 = 0');
        }
        $team = $scope === 'team' ? self::visibleEmployees('task.read') : [];
        $managed = Project::query()->where('manager_id', $me)->pluck('id')->all();
        $teamProjects = ($scope === 'team' && $team !== 'all' && $team !== [])
            ? self::activeProjectMembers()->whereIn('employee_id', $team)->pluck('project_id')->unique()->all()
            : [];

        return $query->where(function (Builder $q) use ($me, $team, $managed, $teamProjects) {
            $q->where('assignee_id', $me)->orWhere('reviewer_id', $me);
            if ($managed) {
                $q->orWhereIn('project_id', $managed);
            }
            if (is_array($team) && $team) {
                $q->orWhereIn('assignee_id', $team);
            }
            if ($teamProjects) {
                $q->orWhereIn('project_id', $teamProjects);
            }
        });
    }

    /* ------------------------------------------------------------ sensitive actions */

    /** True when the caller authenticated within the re-authentication window (default 10 minutes). */
    public static function reauthFresh(?int $withinMinutes = null): bool
    {
        $session = Ctx::get()->session;
        if ($session === null) {
            return false;
        }
        $withinMinutes ??= (int) config('portal.session.reauth_minutes', 10);

        return $session->auth_time !== null && $session->auth_time->diffInSeconds(now()) <= $withinMinutes * 60;
    }

    /** 401 REAUTH_REQUIRED unless the caller re-authenticated recently (sensitive approvals, section 4). */
    public static function requireReauth(): void
    {
        if (! self::reauthFresh()) {
            Api::fail(401, 'REAUTH_REQUIRED', 'Please re-authenticate to confirm this sensitive action.');
        }
    }
}
