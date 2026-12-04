<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AccessControl;
use App\Domain\People\Accounts;
use App\Domain\People\Directory;
use App\Domain\People\Invitations;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Idempotency;
use App\Models\Employee;
use App\Models\Invitation;
use App\Models\Team;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Logins created by an administrator: the account is active at once, with a password the
 * administrator shares with the employee (returned only in the response, never stored in clear or
 * audited). The same rules as invitations apply: only the owner may create privileged roles.
 */
class AccountController extends Controller
{
    /** POST /accounts */
    public function store(Request $request): JsonResponse
    {
        if (! Authz::can('user.invite') && ! Authz::hasRole('OWNER')) {
            Api::forbidden();
        }
        $data = Api::input($request, [
            'email' => 'nullable|string|max:190',
            'displayName' => 'nullable|string|max:120',
            'role' => 'nullable|string',
            'teamId' => 'nullable|string',
            'title' => 'nullable|string|max:120',
            'password' => 'nullable|string|max:200',
            'validTo' => 'nullable|date_format:Y-m-d',
        ]);
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $name = trim((string) ($data['displayName'] ?? ''));
        $role = (string) ($data['role'] ?? '');
        $teamId = (string) ($data['teamId'] ?? '');
        $title = trim((string) ($data['title'] ?? ''));
        $chosen = (string) ($data['password'] ?? '');
        $validTo = $data['validTo'] ?? null;

        $errors = [];
        if ($email === '' || ! preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) {
            $errors['email'] = 'Enter a valid work email.';
        }
        if ($name === '') {
            $errors['displayName'] = 'Enter the full name.';
        }
        if (! in_array($role, AccessControl::roleKeys(), true)) {
            $errors['role'] = 'Choose a role.';
        }
        if ($chosen !== '' && mb_strlen($chosen) < Accounts::MIN_PASSWORD) {
            $errors['password'] = 'Use at least '.Accounts::MIN_PASSWORD.' characters, or leave it empty to generate one.';
        }
        if ($validTo !== null && $validTo < now()->toDateString()) {
            $errors['validTo'] = 'The end date must not be in the past.';
        }
        $password = $chosen !== '' ? $chosen : Accounts::generatePassword();

        [$user, $employee] = DB::transaction(function () use ($email, $name, $role, $teamId, $title, $password, $validTo, $errors): array {
            Invitations::expireStale();
            if (! isset($errors['email']) && User::query()->where('email', $email)->where('status', '!=', 'INVITED')->exists()) {
                $errors['email'] = 'This person already has an account.';
            }
            $team = null;
            if ($teamId !== '' && ($team = Team::query()->find($teamId)) === null) {
                $errors['teamId'] = 'Choose a team.';
            }
            if ($errors !== []) {
                Api::validation($errors);
            }
            if (AccessControl::isPrivileged($role) && ! Authz::hasRole('OWNER')) {
                Api::forbidden('Only the owner can create accounts with privileged roles.');
            }

            // A pending invitation for the same person is superseded by the login created here.
            Invitation::query()->where('email', $email)->where('status', 'PENDING')->lockForUpdate()->get()
                ->each(function (Invitation $invitation): void {
                    $invitation->forceFill(['status' => 'REVOKED'])->save();
                    Audit::log('invitation.revoke', 'Invitation', $invitation->id, ['reason' => 'Replaced by a login created by an administrator', 'before' => ['status' => 'PENDING'], 'after' => ['status' => 'REVOKED']]);
                });

            [$user, $employee] = Invitations::prepareAccount($email, $role, $team, $role === 'AUDITOR' ? $validTo : null, 'ACTIVE', $name, $title !== '' ? $title : null);
            $user->forceFill([
                'password' => Hash::make($password),
                'password_changed_at' => now(),
                'must_change_password' => true,
                'failed_logins' => 0,
                'locked_until' => null,
            ])->save();
            Audit::log('account.create', 'User', $user->id, ['after' => Api::compact(['email' => $email, 'displayName' => $name, 'role' => $role, 'teamId' => $team?->id, 'employeeId' => $employee?->id])]);

            return [$user, $employee];
        });

        $this->dontKeepForReplay($request);

        return response()->json([
            'employee' => $employee !== null ? Directory::row($employee->refresh()) : null,
            'user' => $this->userDto($user->refresh()),
            'password' => $password,
            'signInUrl' => Accounts::signInUrl(),
        ], 201);
    }

    /** POST /users/{id}/password — an administrator sets a new password the employee must change. */
    public function resetPassword(Request $request, string $id): JsonResponse
    {
        $owner = Authz::hasRole('OWNER');
        if (! Authz::can('user.invite') && ! Authz::can('user.deactivate') && ! $owner) {
            Api::forbidden();
        }
        $data = Api::input($request, ['password' => 'nullable|string|max:200']);
        $chosen = (string) ($data['password'] ?? '');
        if ($chosen !== '' && mb_strlen($chosen) < Accounts::MIN_PASSWORD) {
            Api::validation(['password' => 'Use at least '.Accounts::MIN_PASSWORD.' characters, or leave it empty to generate one.']);
        }
        $password = $chosen !== '' ? $chosen : Accounts::generatePassword();

        $email = DB::transaction(function () use ($id, $password, $owner): string {
            $user = User::query()->lockForUpdate()->find($id);
            if ($user === null) {
                Api::notFound('User not found.');
            }
            if ($user->id === Ctx::userId()) {
                Api::policyBlocked('Change your own password from your account page.');
            }
            if (! $owner && array_filter(Authz::rolesForUser($user), static fn (string $r) => AccessControl::isPrivileged($r)) !== []) {
                Api::forbidden("Only the owner can reset a privileged user's password.");
            }
            if ($user->status === 'INVITED') {
                Api::invalidTransition('This account has not been set up yet.');
            }
            $user->forceFill([
                'password' => Hash::make($password),
                'password_changed_at' => now(),
                'must_change_password' => true,
                'failed_logins' => 0,
                'locked_until' => null,
            ])->save();
            $revoked = Sessions::revokeAllForUser($user->id);
            Audit::log('account.password.reset', 'User', $user->id, ['after' => ['sessionsRevoked' => $revoked]]);

            return $user->email;
        });

        $this->dontKeepForReplay($request);

        return response()->json(['email' => $email, 'password' => $password, 'signInUrl' => Accounts::signInUrl()]);
    }

    /** @return array{id:string,email:string,displayName:string,status:string,roles:list<string>} */
    private function userDto(User $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'displayName' => Directory::userLabel($user, Employee::query()->where('user_id', $user->id)->first()),
            'status' => $user->status,
            'roles' => Authz::rolesForUser($user),
        ];
    }

    /** The password is in the response: never keep it in the idempotency store. */
    private function dontKeepForReplay(Request $request): void
    {
        $request->attributes->set(Idempotency::NO_STORE, true);
    }
}
