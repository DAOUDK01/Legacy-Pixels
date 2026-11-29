<?php

namespace App\Domain\People;

use App\Models\Employee;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Support\Api;
use App\Support\Authz;
use Illuminate\Support\Collection;

/**
 * Employee directory serialization (specification section 15): name, employee code, team, role(s),
 * manager, employment status and work contact. Fields are allow-listed per capability (section 3) —
 * employment dates belong to the private HR boundary and compensation is never exposed here.
 */
final class Directory
{
    /** Work-directory fields every permitted viewer may see. */
    private const PUBLIC_FIELDS = [
        'id', 'organizationId', 'userId', 'employeeCode', 'displayName', 'title', 'teamId', 'managerId',
        'workEmail', 'workPhone', 'employmentStatus', 'timezone', 'avatarColor', 'version', 'createdAt', 'updatedAt',
    ];

    /** Employment dates: the employee, HR/owner (private read) and whoever operates status changes. */
    private const DATE_FIELDS = ['startDate', 'endDate'];

    public static function canManagePeople(): bool
    {
        return Authz::can('employee.manage') || Authz::can('user.deactivate');
    }

    public static function canReadPrivate(string $employeeId): bool
    {
        return Authz::isSelf($employeeId) || Authz::can('employee.private.read');
    }

    public static function canSeeDates(string $employeeId): bool
    {
        return self::canReadPrivate($employeeId) || self::canManagePeople();
    }

    /** Resolve an employee the caller may see; absent and invisible records are both 404. */
    public static function find(string $id): Employee
    {
        $employee = Employee::query()->find($id);
        if ($employee === null || ! Authz::canSeeEmployee('employee.read', $employee->id)) {
            Api::notFound('Employee not found.');
        }

        return $employee;
    }

    public static function row(Employee $employee): array
    {
        return self::rows(collect([$employee]))[0];
    }

    /**
     * @param  Collection<int,Employee>  $employees
     * @return list<array<string,mixed>>
     */
    public static function rows(Collection $employees): array
    {
        if ($employees->isEmpty()) {
            return [];
        }
        $teams = Team::withTrashed()->whereIn('id', $employees->pluck('team_id')->filter()->unique())->pluck('name', 'id');
        $managers = Employee::withTrashed()->whereIn('id', $employees->pluck('manager_id')->filter()->unique())->pluck('display_name', 'id');
        $roles = self::rolesByUser($employees->pluck('user_id')->filter()->all());

        $out = [];
        foreach ($employees as $e) {
            $api = $e->toApi();
            $allowed = self::canSeeDates($e->id) ? array_merge(self::PUBLIC_FIELDS, self::DATE_FIELDS) : self::PUBLIC_FIELDS;
            $row = array_intersect_key($api, array_flip($allowed));
            if ($e->team_id !== null && isset($teams[$e->team_id])) {
                $row['teamName'] = $teams[$e->team_id];
            }
            if ($e->manager_id !== null) {
                $row['managerName'] = $managers[$e->manager_id] ?? 'Unknown';
            }
            $row['roles'] = $e->user_id !== null ? ($roles[$e->user_id] ?? []) : [];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Roles currently in effect, per user, in the canonical role order.
     *
     * @param  iterable<string>  $userIds
     * @return array<string,list<string>>
     */
    public static function rolesByUser(iterable $userIds): array
    {
        $ids = array_values(array_unique(is_array($userIds) ? $userIds : iterator_to_array($userIds)));
        if ($ids === []) {
            return [];
        }
        $today = now()->toDateString();
        $order = array_flip(array_keys(config('rbac.labels', [])));
        $out = [];
        RoleAssignment::query()
            ->whereIn('user_id', $ids)
            ->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->get(['user_id', 'role'])
            ->each(function (RoleAssignment $ra) use (&$out): void {
                $out[$ra->user_id][$ra->role] = true;
            });
        foreach ($out as $userId => $set) {
            $roles = array_keys($set);
            usort($roles, static fn (string $a, string $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));
            $out[$userId] = $roles;
        }

        return $out;
    }

    /** Display name for a user: the employee's name, else the account's own label. */
    public static function userLabel(User $user, ?Employee $employee = null): string
    {
        return $employee?->display_name ?? $user->display_name ?? $user->email;
    }

    /** @return array<string,string> employee id => display name */
    public static function employeeNames(iterable $employeeIds): array
    {
        $ids = collect($employeeIds)->filter()->unique()->values();

        return $ids->isEmpty() ? [] : Employee::withTrashed()->whereIn('id', $ids)->pluck('display_name', 'id')->all();
    }

    /** Name of the acting user for history lines. */
    public static function actorName(): string
    {
        $ctx = \App\Support\Ctx::get();

        return $ctx->employee?->display_name ?? $ctx->user?->display_name ?? $ctx->user?->email ?? 'System';
    }
}
