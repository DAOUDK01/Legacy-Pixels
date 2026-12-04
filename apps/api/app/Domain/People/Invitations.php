<?php

namespace App\Domain\People;

use App\Models\Employee;
use App\Models\Invitation;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Invitations (specification section 4): only to an approved organization and role; the link is
 * single use and expires. Only the SHA-256 hash of the token is stored — the raw value exists only in
 * the e-mail sent to the invitee.
 *
 * Creating an invitation prepares the INVITED account and (except for external auditors) an INVITED
 * employee placeholder, so the first identity-provider sign-in can link by subject and activate it.
 */
final class Invitations
{
    /** External auditors get read-only access for a defined period; this is the default length. */
    public const AUDITOR_DEFAULT_DAYS = 30;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The invitation link (e-mailed, and shown once to the inviter so it can be shared another way). */
    public static function link(string $token): string
    {
        return rtrim((string) config('portal.portal_url'), '/').'/login/?invite='.urlencode($token);
    }

    /**
     * The still-redeemable invitation for a raw token, without consuming it. Unknown, expired, revoked
     * and used tokens all fail the same way.
     */
    public static function findRedeemable(string $token): Invitation
    {
        $invitation = $token === '' ? null : Invitation::query()->withoutGlobalScopes()->where('token_hash', self::hash($token))->first();
        if ($invitation === null || $invitation->status !== 'PENDING' || $invitation->expires_at->isPast()) {
            Api::invalidTransition('This invitation link is no longer valid.');
        }

        return $invitation;
    }

    /** Pending invitations past their expiry become EXPIRED (also done by the scheduled prune). */
    public static function expireStale(): int
    {
        return Invitation::query()->where('status', 'PENDING')->where('expires_at', '<', now())->update(['status' => 'EXPIRED']);
    }

    /**
     * Prepare the account behind an invitation or a directly created login: the user, the employee
     * record (external auditors have none) and the approved role assignments, replacing whatever an
     * earlier invitation prepared. With $status INVITED the account stays inert until the invitation
     * is accepted; with ACTIVE (an administrator created the login) it can sign in straight away.
     *
     * Must run inside a transaction.
     *
     * @param  'INVITED'|'ACTIVE'  $status
     * @return array{0:User,1:?Employee}
     */
    public static function prepareAccount(string $email, string $role, ?Team $team, ?string $auditorValidTo = null, string $status = 'INVITED', ?string $displayName = null, ?string $title = null): array
    {
        $active = $status === 'ACTIVE';
        $user = User::query()->where('email', $email)->lockForUpdate()->first();
        if ($user === null) {
            $user = User::query()->create(['email' => $email, 'display_name' => $displayName ?? self::nameFromEmail($email), 'status' => $status, 'mfa_enrolled' => false]);
        } elseif ($active) {
            $user->forceFill(['status' => 'ACTIVE'] + ($displayName !== null ? ['display_name' => $displayName] : []))->save();
        }

        // External auditors have no employee record; everyone else gets an employee record (INVITED placeholder for invitations).
        // A deleted employee record still owns the user's link (user_id is unique): re-inviting the person restores it.
        $employee = Employee::withTrashed()->where('user_id', $user->id)->lockForUpdate()->first();
        if ($employee?->trashed()) {
            if ($role === 'AUDITOR') {
                $employee = null;
            } else {
                $employee->restore();
                $employee->forceFill(['employment_status' => $status, 'end_date' => null, 'start_date' => Tz::today()]);
                $employee->version = (int) $employee->version + 1;
                $employee->save();
                Audit::log('employee.restore', 'Employee', $employee->id, ['reason' => $active ? 'Login created' : 'Re-invited', 'after' => ['employmentStatus' => $status]]);
            }
        }
        if ($role !== 'AUDITOR') {
            if ($employee === null) {
                $employee = Employee::query()->create([
                    'user_id' => $user->id,
                    'employee_code' => self::nextEmployeeCode(),
                    'display_name' => $displayName ?? $user->display_name ?? self::nameFromEmail($email),
                    'title' => $title ?? '',
                    'team_id' => $team?->id,
                    'manager_id' => $team?->manager_employee_id,
                    'work_email' => $email,
                    'start_date' => Tz::today(),
                    'employment_status' => $status,
                    'timezone' => Ctx::timezone(),
                ]);
                if ($team !== null) {
                    TeamMembership::query()->create(['team_id' => $team->id, 'employee_id' => $employee->id, 'effective_from' => now()->toDateString()]);
                }
            } else {
                if ($team !== null && $employee->team_id !== $team->id) {
                    $employee->team_id = $team->id;
                    $employee->manager_id = $team->manager_employee_id !== $employee->id ? $team->manager_employee_id : $employee->manager_id;
                    $employee->version = (int) $employee->version + 1;
                    $employee->save();
                    Teams::moveEmployee($employee, $team->id);
                }
                if ($active) {
                    // The invited placeholder becomes the real record.
                    $employee->forceFill(array_filter([
                        'employment_status' => $employee->employment_status === 'INVITED' ? 'ACTIVE' : null,
                        'display_name' => $displayName,
                        'title' => $title,
                    ], static fn ($v) => $v !== null));
                    if ($employee->isDirty()) {
                        $employee->version = (int) $employee->version + 1;
                        $employee->save();
                    }
                }
            }
        }

        // The approved role: replaces whatever an earlier (revoked or expired) invitation prepared.
        AccessControl::endRoleAssignments($user->id);
        $today = now()->toDateString();
        $roles = $role === 'AUDITOR' || $role === 'EMPLOYEE' ? [$role] : [$role, 'EMPLOYEE'];
        foreach ($roles as $r) {
            $scope = AccessControl::defaultScope($r);
            RoleAssignment::query()->create([
                'user_id' => $user->id,
                'role' => $r,
                'scope_type' => $scope,
                'scope_id' => $scope === 'team' ? $team?->id : null,
                'valid_from' => $today,
                'valid_to' => $r === 'AUDITOR' ? ($auditorValidTo ?? now()->addDays(self::AUDITOR_DEFAULT_DAYS)->toDateString()) : null,
                'approved_by' => Ctx::userId(),
            ]);
        }

        return [$user, $employee];
    }

    /**
     * Must run inside a transaction.
     *
     * @return array{0:Invitation,1:string} the invitation and the raw single-use token (never stored)
     */
    public static function create(string $email, string $role, ?Team $team, ?string $auditorValidTo = null): array
    {
        [, $employee] = self::prepareAccount($email, $role, $team, $auditorValidTo);

        $token = Str::random(64);
        $invitation = Invitation::query()->create([
            'email' => $email,
            'role' => $role,
            'team_id' => $team?->id,
            'employee_id' => $employee?->id,
            'token_hash' => self::hash($token),
            'expires_at' => now()->addDays((int) config('portal.invitation_days', 7)),
            'status' => 'PENDING',
            'created_by' => Ctx::userId(),
        ]);

        // Sent only once the invitation is committed; the token never touches the queue or the logs.
        $expiresAt = $invitation->expires_at;
        DB::afterCommit(static function () use ($email, $token, $expiresAt): void {
            try {
                Mail::to($email)->send(new InvitationMail($token, $expiresAt));
            } catch (Throwable $e) {
                Log::warning('invitation.mail_failed', ['error' => class_basename($e)]);
            }
        });

        return [$invitation, $token];
    }

    /** Must run inside a transaction with the invitation locked. */
    public static function revoke(Invitation $invitation): Invitation
    {
        if ($invitation->status === 'PENDING' && $invitation->expires_at->isPast()) {
            $invitation->forceFill(['status' => 'EXPIRED'])->save();
        }
        if ($invitation->status !== 'PENDING') {
            Api::invalidTransition('Only pending invitations can be revoked.');
        }
        $invitation->forceFill(['status' => 'REVOKED'])->save();

        // The prepared account never became active: withdraw the role that was approved for it.
        $user = User::query()->where('email', $invitation->email)->where('status', 'INVITED')->first();
        if ($user !== null) {
            AccessControl::endRoleAssignments($user->id);
        }

        return $invitation;
    }

    /**
     * Redeem an invitation link. Unknown, expired, revoked and already used tokens all fail the same
     * way; a valid token is consumed (single use) and activates the prepared account.
     */
    public static function consume(string $token): Invitation
    {
        return DB::transaction(function () use ($token): Invitation {
            $invitation = Invitation::query()->withoutGlobalScopes()->where('token_hash', self::hash($token))->lockForUpdate()->first();
            if ($invitation === null || $invitation->status !== 'PENDING' || $invitation->expires_at->isPast()) {
                Api::invalidTransition('This invitation link is no longer valid.');
            }
            $invitation->forceFill(['status' => 'ACCEPTED', 'accepted_at' => now()])->save();
            $user = User::query()->withoutGlobalScopes()->where('organization_id', $invitation->organization_id)
                ->where('email', $invitation->email)->where('status', 'INVITED')->lockForUpdate()->first();
            if ($user !== null) {
                $user->forceFill(['status' => 'ACTIVE'])->save();
                Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->where('employment_status', 'INVITED')->update(['employment_status' => 'ACTIVE']);
            }

            return $invitation;
        });
    }

    /** "maryam.siddiqui@…" -> "Maryam Siddiqui"; HR corrects the display name later if needed. */
    public static function nameFromEmail(string $email): string
    {
        $local = preg_replace('/\+.*$/', '', Str::before($email, '@'));
        $name = trim((string) preg_replace('/[._\-]+/', ' ', (string) $local));

        return $name === '' ? $email : Str::title($name);
    }

    /** Next free "LP-NNN" employee code; the unique index is the last line of defence under a race. */
    public static function nextEmployeeCode(): string
    {
        $max = 0;
        foreach (Employee::withTrashed()->pluck('employee_code') as $code) {
            if (preg_match('/^LP-(\d+)$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return sprintf('LP-%03d', $max + 1);
    }
}
