<?php

namespace App\Domain\People;

use App\Models\CapabilityGrant;
use App\Models\Employee;
use App\Models\RoleAssignment;
use App\Support\Authz;

/**
 * Rules shared by role assignments, capability grants, invitations and status changes
 * (specification section 3): privileged roles are owner-controlled and an organization always keeps
 * at least one active owner.
 */
final class AccessControl
{
    public const SCOPE_TYPES = ['organization', 'team', 'project', 'self'];

    /** Sensitive capabilities that are never implied by a role other than the owner's (section 3). */
    private const SENSITIVE_CAPABILITIES = [
        'monitoring.evidence.read:organization',
        'compensation.read:organization',
        'payroll.read:organization',
        'employee.private.read:organization',
    ];

    public const EMERGENCY_MAX_DAYS = 7;

    /** @return list<string> */
    public static function roleKeys(): array
    {
        return array_keys(config('rbac.roles', []));
    }

    public static function isPrivileged(string $role): bool
    {
        return in_array($role, config('rbac.privileged', []), true);
    }

    /** Every "action.resource:scope" string that may be granted as an explicit capability. @return list<string> */
    public static function grantablePermissions(): array
    {
        $known = self::SENSITIVE_CAPABILITIES;
        foreach (config('rbac.roles', []) as $permissions) {
            foreach ($permissions as $permission) {
                $known[] = $permission;
            }
        }
        $known = array_values(array_unique($known));
        sort($known);

        return $known;
    }

    /** Default scope for a role granted through an invitation. */
    public static function defaultScope(string $role): string
    {
        return match ($role) {
            'MANAGER' => 'team',
            'REVIEWER' => 'project',
            'EMPLOYEE' => 'self',
            default => 'organization',
        };
    }

    /**
     * Users who can currently act as owner: an effective OWNER assignment, an ACTIVE account and
     * (when they have an employee record) ACTIVE employment.
     *
     * @return list<string> user ids
     */
    public static function activeOwnerIds(): array
    {
        $ids = Authz::usersWithRole('OWNER')->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }
        $inactive = Employee::withTrashed()->whereIn('user_id', $ids)
            ->where(fn ($q) => $q->where('employment_status', '!=', 'ACTIVE')->orWhereNotNull('deleted_at'))
            ->pluck('user_id')->all();

        return $ids->reject(static fn (string $id) => in_array($id, $inactive, true))->values()->all();
    }

    public static function isLastActiveOwner(?string $userId): bool
    {
        if ($userId === null) {
            return false;
        }
        $owners = self::activeOwnerIds();

        return count($owners) === 1 && $owners[0] === $userId;
    }

    /** True when ending this OWNER assignment would leave the organization without an active owner. */
    public static function endingLeavesNoOwner(RoleAssignment $assignment): bool
    {
        if ($assignment->role !== 'OWNER') {
            return false;
        }
        $owners = self::activeOwnerIds();
        if (! in_array($assignment->user_id, $owners, true)) {
            return false; // this assignment is not what makes anyone an active owner
        }
        $today = now()->toDateString();
        $stillOwner = RoleAssignment::query()
            ->where('user_id', $assignment->user_id)->where('role', 'OWNER')->where('id', '!=', $assignment->id)
            ->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->exists();

        return ! $stillOwner && count($owners) === 1;
    }

    /**
     * End every role assignment of a user that is in effect or scheduled, and revoke their explicit
     * capability grants (offboarding runbook, section 29). Rows are kept: history stays attributable.
     *
     * @return array{roles:int,grants:int}
     */
    public static function removeAllAccess(string $userId): array
    {
        $roles = self::endRoleAssignments($userId);
        $today = now()->toDateString();
        $grants = CapabilityGrant::query()->where('user_id', $userId)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->update(['revoked_at' => now()]);

        return ['roles' => $roles, 'grants' => $grants];
    }

    /** End (never delete) the role assignments of a user that are in effect or scheduled. */
    public static function endRoleAssignments(string $userId): int
    {
        $today = now()->toDateString();
        $ended = 0;
        RoleAssignment::query()->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->lockForUpdate()->get()
            ->each(function (RoleAssignment $assignment) use (&$ended): void {
                self::endNow($assignment);
                $ended++;
            });

        return $ended;
    }

    /**
     * Ends an assignment with immediate effect. Role validity is evaluated per calendar day, so the
     * last valid day is yesterday — the caller is denied on their very next request.
     */
    public static function endNow(RoleAssignment $assignment): RoleAssignment
    {
        $assignment->valid_to = now()->subDay()->toDateString();
        $assignment->version = (int) $assignment->version + 1;
        $assignment->save();

        return $assignment;
    }
}
