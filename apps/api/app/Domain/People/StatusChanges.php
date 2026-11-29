<?php

namespace App\Domain\People;

use App\Models\Asset;
use App\Models\AuthSession;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Invitation;
use App\Models\TeamMembership;
use App\Models\TrackingSession;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Sessions;
use App\Support\Tz;
use App\Support\Versioning;
use Illuminate\Support\Str;

/**
 * Suspension, reactivation, offboarding and account deactivation (specification sections 4 and 15,
 * offboarding runbook in section 29).
 *
 * Every method must be called inside the caller's DB transaction. Access is revoked immediately —
 * portal sessions, device credentials and open tracking sessions — while employment records,
 * submissions, attendance and payroll are never deleted or re-attributed.
 */
final class StatusChanges
{
    public const ACTIONS = ['SUSPEND', 'REACTIVATE', 'OFFBOARD'];

    /** Apply an employment status change to a locked employee row. */
    public static function apply(Employee $employee, string $action, string $reason): Employee
    {
        if (Authz::isSelf($employee->id)) {
            Api::policyBlocked("You can't change your own employment status.");
        }
        $user = $employee->user_id !== null ? User::query()->lockForUpdate()->find($employee->user_id) : null;
        if ($action !== 'REACTIVATE' && AccessControl::isLastActiveOwner($user?->id)) {
            Api::policyBlocked('The organization must keep at least one active owner.');
        }

        $from = $employee->employment_status;
        $after = [];
        switch ($action) {
            case 'SUSPEND':
                if ($from !== 'ACTIVE') {
                    Api::invalidTransition('Only active employees can be suspended.');
                }
                $employee->employment_status = 'SUSPENDED';
                break;
            case 'REACTIVATE':
                if ($from !== 'SUSPENDED') {
                    Api::invalidTransition('Only suspended employees can be reactivated.');
                }
                $employee->employment_status = 'ACTIVE';
                break;
            case 'OFFBOARD':
                if (! in_array($from, ['ACTIVE', 'SUSPENDED'], true)) {
                    Api::invalidTransition("This employee can't be offboarded.");
                }
                $employee->employment_status = 'OFFBOARDED';
                $employee->end_date = Tz::today();
                $after['endDate'] = Tz::today();
                break;
            default:
                Api::validation(['action' => 'Unknown action.']);
        }
        Versioning::bump($employee);
        $employee->save();
        $after = ['employmentStatus' => $employee->employment_status] + $after;

        if ($action === 'REACTIVATE') {
            // Portal access returns; device enrollment must be repeated (revoked credentials stay revoked).
            if ($user !== null && $user->status === 'SUSPENDED') {
                $user->forceFill(['status' => 'ACTIVE'])->save();
            }
        } else {
            $after += self::revokeAccess($user, $employee, $reason, $action === 'OFFBOARD' ? 'OFFBOARDED' : 'SUSPENDED');
        }

        if ($action === 'OFFBOARD') {
            $after['assetsToReturn'] = self::requestAssetReturns($employee);
            if ($user !== null) {
                $removed = AccessControl::removeAllAccess($user->id);
                $after['rolesEnded'] = $removed['roles'];
                $after['grantsRevoked'] = $removed['grants'];
            }
        }

        Audit::log('employee.'.strtolower($action), 'Employee', $employee->id, [
            'reason' => $reason,
            'before' => ['employmentStatus' => $from],
            'after' => $after,
        ]);
        self::notify($employee, $action);

        return $employee;
    }

    /**
     * Deactivate a portal account (user.deactivate): the same access revocation as a suspension.
     * The linked employee, when active, is suspended with it.
     */
    public static function deactivateUser(User $user, string $reason): void
    {
        if ($user->status !== 'ACTIVE') {
            Api::invalidTransition('Only active accounts can be deactivated.');
        }
        $employee = Employee::query()->where('user_id', $user->id)->lockForUpdate()->first();
        $before = ['status' => $user->status];
        $employeeBefore = $employee?->employment_status;
        if ($employee !== null && $employee->employment_status === 'ACTIVE') {
            $employee->employment_status = 'SUSPENDED';
            Versioning::bump($employee);
            $employee->save();
        }
        $after = ['status' => 'SUSPENDED'] + self::revokeAccess($user, $employee, $reason, 'SUSPENDED');

        Audit::log('user.deactivate', 'User', $user->id, ['reason' => $reason, 'before' => $before, 'after' => $after]);
        if ($employee !== null && $employeeBefore !== $employee->employment_status) {
            Audit::log('employee.suspend', 'Employee', $employee->id, [
                'reason' => $reason,
                'before' => ['employmentStatus' => $employeeBefore],
                'after' => ['employmentStatus' => $employee->employment_status],
            ]);
        }
        $name = Directory::userLabel($user, $employee);
        $ownerNotice = ['Account deactivated', "$name was deactivated; sessions and device keys revoked.", '/admin?tab=roles'];
        if ($employee !== null) {
            self::notify($employee, 'SUSPEND', $ownerNotice);
        } else {
            Notifier::role('OWNER', 'SECURITY', $ownerNotice[0], $ownerNotice[1], $ownerNotice[2], true);
        }
    }

    /**
     * Soft-delete an employee record (employee.manage). Never yourself, never an owner. The account is
     * closed first exactly like an offboarding — sessions, device keys and tracking stop, role
     * assignments end, capability grants are revoked, assets in custody are queued for return — and the
     * row is then soft-deleted so history (attendance, payroll, submissions, audit) keeps resolving it.
     */
    public static function delete(Employee $employee, ?string $reason): void
    {
        if (Authz::isSelf($employee->id)) {
            Api::policyBlocked("You can't delete your own employee record.");
        }
        $user = $employee->user_id !== null ? User::query()->lockForUpdate()->find($employee->user_id) : null;
        if ($user !== null && in_array('OWNER', Authz::rolesForUser($user), true)) {
            Api::policyBlocked("The owner's employee record can't be deleted. Transfer ownership first.");
        }
        $reason ??= 'Employee record deleted';

        $before = ['employmentStatus' => $employee->employment_status, 'displayName' => $employee->display_name, 'employeeCode' => $employee->employee_code];
        if ($employee->employment_status !== 'OFFBOARDED') {
            $employee->employment_status = 'OFFBOARDED';
            $employee->end_date ??= Tz::today();
        }
        $employee->team_id = null;
        Versioning::bump($employee);
        $employee->save();

        $after = self::revokeAccess($user, $employee, $reason, 'OFFBOARDED');
        $after['assetsToReturn'] = self::requestAssetReturns($employee);
        if ($user !== null) {
            $removed = AccessControl::removeAllAccess($user->id);
            $after['rolesEnded'] = $removed['roles'];
            $after['grantsRevoked'] = $removed['grants'];
            Invitation::query()->where('email', $user->email)->where('status', 'PENDING')->update(['status' => 'REVOKED', 'updated_at' => now()]);
        }
        $today = now()->toDateString();
        $after['teamMembershipsEnded'] = TeamMembership::query()->where('employee_id', $employee->id)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->update(['effective_to' => now()->subDay()->toDateString(), 'updated_at' => now()]);

        $employee->delete();
        $after['deleted'] = true;
        Audit::log('employee.delete', 'Employee', $employee->id, ['reason' => $reason, 'before' => $before, 'after' => $after]);
        Ctx::get()->memo = [];
    }

    /**
     * Revoke portal sessions, device credentials and open tracking sessions.
     *
     * @return array{sessionsRevoked:int,devicesRevoked:int,trackingStopped:int}
     */
    private static function revokeAccess(?User $user, ?Employee $employee, string $reason, string $userStatus): array
    {
        $sessions = 0;
        if ($user !== null) {
            $user->forceFill(['status' => $userStatus])->save();
            $sessions = Sessions::revokeAllForUser($user->id);
        }

        $devices = 0;
        $tracking = 0;
        if ($employee !== null) {
            $now = now();
            Device::query()->where('employee_id', $employee->id)->where('status', '!=', 'REVOKED')->lockForUpdate()->get()
                ->each(function (Device $device) use ($reason, $now, &$devices): void {
                    $previous = $device->status;
                    $device->forceFill(['status' => 'REVOKED', 'revoked_at' => $now, 'revoked_reason' => Str::limit($reason, 250, '')])->save();
                    Audit::log('device.revoke', 'Device', $device->id, ['reason' => $reason, 'before' => ['status' => $previous], 'after' => ['status' => 'REVOKED']]);
                    $devices++;
                });
            TrackingSession::query()->where('employee_id', $employee->id)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('state', '!=', 'STOPPED'))
                ->lockForUpdate()->get()
                ->each(function (TrackingSession $session) use ($now, &$tracking): void {
                    $session->forceFill([
                        'state' => 'STOPPED',
                        'ended_at' => $session->ended_at ?? $now,
                        'stop_reason' => 'ACCESS_REVOKED',
                        'authorization_expires_at' => $now,
                    ])->save();
                    $tracking++;
                });
        }

        return ['sessionsRevoked' => $sessions, 'devicesRevoked' => $devices, 'trackingStopped' => $tracking];
    }

    /** Offboarding initiates asset recovery: every asset in custody moves to RETURN_REQUESTED. */
    private static function requestAssetReturns(Employee $employee): int
    {
        $assets = Asset::query()->where('assigned_employee_id', $employee->id)->where('state', 'ASSIGNED')->lockForUpdate()->get();
        foreach ($assets as $asset) {
            $asset->state = 'RETURN_REQUESTED';
            Versioning::bump($asset);
            $asset->save();
            AssetRegister::event($asset, 'RETURN_REQUESTED', 'offboarding', $employee->id);
            Audit::log('asset.return_request', 'Asset', $asset->id, ['reason' => 'Offboarding', 'before' => ['state' => 'ASSIGNED'], 'after' => ['state' => 'RETURN_REQUESTED']]);
        }
        $pending = Asset::query()->where('assigned_employee_id', $employee->id)->where('state', 'RETURN_REQUESTED')->count();
        if ($pending > 0) {
            Notifier::role('HR', 'ASSET_ACTION', "Asset recovery: {$employee->display_name}", "$pending asset(s) must be collected and their return recorded.", '/assets');
        }

        return $pending;
    }

    /**
     * Payroll, the manager and the owners learn about the change. A manager who is also an owner gets
     * the owner notice only.
     *
     * @param  array{0:string,1:string,2:string}|null  $ownerNotice  [title, body, href] override
     */
    private static function notify(Employee $employee, string $action, ?array $ownerNotice = null): void
    {
        $name = $employee->display_name;
        $href = "/people/{$employee->id}";
        [$payrollTitle, $payrollBody, $managerTitle, $managerBody] = match ($action) {
            'SUSPEND' => [
                "Employee suspended: $name", 'Access was suspended; check attendance and the open payroll period for this employee.',
                "$name was suspended", 'Portal sessions, device keys and tracking were stopped. Reassign urgent work if needed.',
            ],
            'REACTIVATE' => [
                "Employee reactivated: $name", 'Portal access was restored; check attendance and the open payroll period for this employee.',
                "$name was reactivated", 'Portal access was restored. Device enrollment must be repeated.',
            ],
            default => [
                "Final payroll review: $name", 'An employee was offboarded; review their final payroll line.',
                "$name was offboarded", 'Reassign their open tasks and pending reviews. History, submissions and payroll records are preserved.',
            ],
        };
        Notifier::role('PAYROLL', 'PAYROLL_PUBLISHED', $payrollTitle, $payrollBody, '/payroll');

        $owners = $action === 'REACTIVATE' ? [] : AccessControl::activeOwnerIds();
        if ($owners !== []) {
            $notice = $ownerNotice ?? [$managerTitle, 'Portal sessions, device keys and tracking sessions were revoked.', $href];
            Notifier::role('OWNER', 'SECURITY', $notice[0], $notice[1], $notice[2], true);
        }
        if ($employee->manager_id !== null && $employee->manager_id !== Ctx::employeeId()) {
            $managerUserId = Employee::query()->whereKey($employee->manager_id)->value('user_id');
            if (! in_array($managerUserId, $owners, true)) {
                Notifier::employee($employee->manager_id, 'SECURITY', $managerTitle, $managerBody, $href, true);
            }
        }
    }

    /** Live (not revoked, not expired) portal sessions of a user — used by the offboarding checklist. */
    public static function liveSessionCount(?string $userId): int
    {
        if ($userId === null) {
            return 0;
        }

        return AuthSession::query()->where('user_id', $userId)->whereNull('revoked_at')->where('expires_at', '>', now())->count();
    }
}
