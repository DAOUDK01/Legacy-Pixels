<?php

namespace App\Http\Controllers\V1\Identity;

use App\Domain\People\Invitations;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Me;
use App\Support\Oidc;
use App\Support\Rbac;
use App\Support\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign-in, sign-out and re-authentication (specification section 4).
 *
 * Production uses OpenID Connect (/auth/oidc/start -> provider -> /auth/oidc/callback).
 * The persona picker (/auth/personas, /auth/login) is a development stand-in for the identity
 * provider and only exists when `portal.dev_login` is on, which is impossible in production.
 */
class AuthController extends Controller
{
    private const OIDC_STATE_COOKIE = 'lp_oidc_state';

    /** Which sign-in methods this deployment offers (the login page adapts to it). */
    public function methods(): JsonResponse
    {
        return response()->json([
            'devLogin' => (bool) config('portal.dev_login'),
            'passwordLogin' => (bool) config('portal.password_login'),
            'oidc' => Oidc::configured(),
        ]);
    }

    /* ------------------------------------------------------------ development sign-in */

    public function personas(): JsonResponse
    {
        $this->devOnly();

        $users = User::query()->withoutGlobalScopes()->where('status', '!=', 'INVITED')->orderBy('created_at')->orderBy('email')->get();
        $employees = Employee::query()->withoutGlobalScopes()->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');

        $out = $users->map(function (User $user) use ($employees) {
            $employee = $employees->get($user->id);
            $roles = Authz::rolesForUser($user);

            return [
                'sort' => $employee?->employee_code ?? 'ZZZ-'.$user->email,
                'userId' => $user->id,
                'name' => $employee?->display_name ?? $user->display_name ?? Str::headline(Str::before($user->email, '@')),
                'title' => $employee?->title ?? 'External Auditor',
                'roles' => array_map(static fn (string $r) => Rbac::label($r), $roles),
                'color' => $employee?->avatar_color ?? '#475569',
                'mfa' => (bool) $user->mfa_enrolled,
            ];
        })->sortBy('sort')->map(static fn (array $p) => array_diff_key($p, ['sort' => 1]))->values();

        return response()->json($out);
    }

    public function login(Request $request): JsonResponse
    {
        $this->devOnly();
        $data = Api::input($request, ['userId' => 'required|string']);
        $user = User::query()->withoutGlobalScopes()->find($data['userId']);
        if ($user === null) {
            Api::notFound('Unknown account.');
        }

        return $this->establishSession($user, $request);
    }

    /* ------------------------------------------------------------ email + password */

    /** Email + password sign-in (only when enabled and the account has a password set). */
    public function passwordLogin(Request $request): JsonResponse
    {
        if (! config('portal.password_login')) {
            Api::notFound();
        }
        $data = Api::input($request, ['email' => 'required|string|max:255', 'password' => 'required|string|max:200']);
        $email = Str::lower(trim($data['email']));
        $invalid = fn () => Api::fail(401, 'AUTH_REQUIRED', 'Email or password is incorrect.');

        $user = User::query()->withoutGlobalScopes()->where('email', $email)->first();
        if ($user === null || empty($user->password)) {
            // Same work as a real check so the response time does not reveal which emails exist.
            Hash::make($data['password']);
            $invalid();
        }

        Ctx::setOrganization($user->organization_id);
        if ($user->locked_until !== null && Carbon::parse($user->locked_until)->isFuture()) {
            Audit::log('auth.login', 'Session', $user->id, ['result' => 'DENIED', 'reason' => 'Temporarily locked', 'actorType' => 'USER', 'actorId' => $user->id, 'actorLabel' => $user->email]);
            Api::fail(429, 'RATE_LIMITED', 'Too many failed attempts. Try again in a few minutes.', ['retryable' => true]);
        }

        if (! Hash::check($data['password'], (string) $user->password)) {
            $lock = config('portal.password_lockout');
            $failed = (int) $user->failed_logins + 1;
            $user->forceFill([
                'failed_logins' => $failed >= $lock['attempts'] ? 0 : $failed,
                'locked_until' => $failed >= $lock['attempts'] ? now()->addMinutes($lock['minutes']) : null,
            ])->save();
            Audit::log('auth.login', 'Session', $user->id, ['result' => 'DENIED', 'reason' => 'Wrong password', 'actorType' => 'USER', 'actorId' => $user->id, 'actorLabel' => $user->email]);
            $invalid();
        }

        if (Hash::needsRehash((string) $user->password)) {
            $user->password = Hash::make($data['password']);
        }
        $user->forceFill(['failed_logins' => 0, 'locked_until' => null])->save();

        return $this->establishSession($user, $request);
    }

    /** What an invitation link is for (email and role), so the invitee can confirm before choosing a password. */
    public function invitation(Request $request): JsonResponse
    {
        if (! config('portal.password_login')) {
            Api::notFound();
        }
        $invitation = Invitations::findRedeemable((string) $request->query('token', ''));

        return response()->json([
            'email' => $invitation->email,
            'role' => $invitation->role,
            'displayName' => Invitations::nameFromEmail($invitation->email),
            'expiresAt' => Api::ts($invitation->expires_at),
        ]);
    }

    /** Redeem an invitation link: consume it (single use), set the password and sign in. */
    public function acceptInvitation(Request $request): JsonResponse
    {
        if (! config('portal.password_login')) {
            Api::notFound();
        }
        $data = Api::input($request, [
            'token' => 'required|string|max:200',
            'password' => 'required|string|min:12|max:200',
            'displayName' => 'nullable|string|max:120',
        ]);
        $pending = Invitations::findRedeemable($data['token']);
        Ctx::setOrganization($pending->organization_id);

        $user = DB::transaction(function () use ($data, $pending): User {
            $invitation = Invitations::consume($data['token']);
            $user = User::query()->withoutGlobalScopes()->where('organization_id', $invitation->organization_id)
                ->where('email', $invitation->email)->lockForUpdate()->first();
            if ($user === null || $user->status !== 'ACTIVE') {
                Api::invalidTransition('This invitation link is no longer valid.');
            }
            $name = trim((string) ($data['displayName'] ?? ''));
            $user->forceFill(['password' => Hash::make($data['password']), 'password_changed_at' => now(), 'failed_logins' => 0, 'locked_until' => null]
                + ($name !== '' ? ['display_name' => $name] : []))->save();
            if ($name !== '') {
                Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->update(['display_name' => $name]);
            }
            Audit::log('invitation.accept', 'Invitation', $pending->id, ['actorType' => 'USER', 'actorId' => $user->id, 'actorLabel' => $user->email]);

            return $user;
        });

        return $this->establishSession($user->refresh(), $request);
    }

    /** Change your own password (requires the current one). */
    public function changePassword(Request $request): JsonResponse
    {
        $data = Api::input($request, ['currentPassword' => 'required|string|max:200', 'newPassword' => 'required|string|min:12|max:200']);
        $user = Ctx::user();
        if (empty($user->password) || ! Hash::check($data['currentPassword'], (string) $user->password)) {
            Api::validation(['currentPassword' => 'Current password is incorrect.']);
        }
        if (hash_equals($data['currentPassword'], $data['newPassword'])) {
            Api::validation(['newPassword' => 'Choose a password different from the current one.']);
        }
        $user->forceFill(['password' => Hash::make($data['newPassword']), 'password_changed_at' => now(), 'must_change_password' => false])->save();
        // Sign out every other session of this user.
        \App\Models\AuthSession::query()->where('user_id', $user->id)->where('id', '!=', Ctx::get()->session->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Audit::log('auth.password.change', 'User', $user->id);

        return response()->json(['ok' => true]);
    }

    /* ------------------------------------------------------------ OpenID Connect */

    public function oidcStart(Request $request): RedirectResponse
    {
        if (! Oidc::configured()) {
            return $this->backToLogin('not_configured');
        }
        $reauth = $request->boolean('reauth');
        try {
            $flow = Oidc::begin(Oidc::safeNext($request->query('next')), $reauth);
        } catch (Throwable $e) {
            Log::error('oidc.start_failed', ['error' => $e->getMessage()]);

            return $this->backToLogin('provider_unavailable');
        }
        $cfg = config('portal.session');

        // Bind the flow to this browser so a login cannot be completed from another one.
        return redirect()->away($flow['url'])
            ->withCookie(cookie(self::OIDC_STATE_COOKIE, $flow['state'], 10, '/', $cfg['domain'], $cfg['secure'], true, false, 'lax'));
    }

    public function oidcCallback(Request $request): RedirectResponse
    {
        $state = (string) $request->query('state', '');
        if ($request->query('error') || $state === '' || ! hash_equals((string) $request->cookie(self::OIDC_STATE_COOKIE, ''), $state)) {
            return $this->backToLogin('sign_in_cancelled');
        }

        try {
            $result = Oidc::complete($state, (string) $request->query('code', ''));
        } catch (Throwable $e) {
            Log::warning('oidc.callback_failed', ['error' => $e->getMessage()]);

            return $this->backToLogin(in_array($e->getMessage(), ['wrong_domain', 'email_not_verified', 'state_expired'], true) ? $e->getMessage() : 'verification_failed');
        }

        $claims = $result['claims'];
        $issuer = rtrim((string) config('portal.oidc.issuer'), '/');
        $subject = (string) $claims['sub'];
        $email = Str::lower((string) ($claims['email'] ?? ''));

        $user = DB::transaction(function () use ($issuer, $subject, $email) {
            // Link by provider subject + organization, never by e-mail alone...
            $user = User::query()->withoutGlobalScopes()->where('provider_issuer', $issuer)->where('provider_subject', $subject)->first();
            if ($user !== null) {
                return $user;
            }
            // ...except the first sign-in of an approved, not yet linked account (invitation or bootstrap).
            $candidate = $email !== '' ? User::query()->withoutGlobalScopes()->where('email', $email)->whereNull('provider_subject')->lockForUpdate()->first() : null;
            if ($candidate === null) {
                return null;
            }
            if ($candidate->status === 'INVITED') {
                $invitation = Invitation::query()->withoutGlobalScopes()->where('organization_id', $candidate->organization_id)
                    ->where('email', $email)->where('status', 'PENDING')->where('expires_at', '>', now())->lockForUpdate()->first();
                if ($invitation === null) {
                    return null; // expired or reused invitation links fail
                }
                $invitation->forceFill(['status' => 'ACCEPTED', 'accepted_at' => now()])->save();
                $candidate->status = 'ACTIVE';
                Employee::query()->withoutGlobalScopes()->where('user_id', $candidate->id)->where('employment_status', 'INVITED')->update(['employment_status' => 'ACTIVE']);
            }
            $candidate->forceFill(['provider_issuer' => $issuer, 'provider_subject' => $subject])->save();

            return $candidate;
        });

        if ($user === null) {
            return $this->backToLogin('not_invited');
        }

        $roles = Authz::rolesForUser($user);
        $privileged = (bool) array_intersect($roles, config('rbac.privileged', []));
        $mfa = Oidc::hasMfa($claims);
        if ($privileged && config('portal.oidc.require_mfa_claim') && ! $mfa) {
            Ctx::setOrganization($user->organization_id);
            Audit::log('auth.login', 'Session', $user->id, ['result' => 'DENIED', 'reason' => 'MFA required for privileged role', 'actorType' => 'USER', 'actorId' => $user->id, 'actorLabel' => $user->email]);

            return $this->backToLogin('mfa_required');
        }
        if ($mfa && ! $user->mfa_enrolled) {
            $user->forceFill(['mfa_enrolled' => true])->save();
        }

        // Re-authentication for a sensitive approval: refresh auth_time on the existing session.
        if ($result['reauth'] && ($session = Sessions::resolve($request)) && $session->user_id === $user->id) {
            $session->forceFill(['auth_time' => now(), 'last_activity_at' => now()])->save();
            Ctx::get()->actAs($user, $session);
            Audit::log('auth.reauthenticate', 'Session', $user->id);

            return redirect()->away(config('portal.portal_url').$result['next'])->withoutCookie(self::OIDC_STATE_COOKIE);
        }

        $blocked = $this->blockedReason($user);
        if ($blocked !== null) {
            Ctx::setOrganization($user->organization_id);
            Audit::log('auth.login', 'Session', $user->id, ['result' => 'DENIED', 'reason' => $blocked, 'actorType' => 'USER', 'actorId' => $user->id, 'actorLabel' => $user->email]);

            return $this->backToLogin('account_inactive');
        }

        [$session, $token, $csrf] = Sessions::start($user, $request);
        $user->forceFill(['last_login' => now()])->save();
        Ctx::get()->actAs($user, $session);
        Audit::log('auth.login', 'Session', $user->id);

        $response = redirect()->away(config('portal.portal_url').$result['next'])->withoutCookie(self::OIDC_STATE_COOKIE);
        foreach (Sessions::cookies($token, $csrf, $session->expires_at) as $cookie) {
            $response->withCookie($cookie);
        }

        return $response;
    }

    /* ------------------------------------------------------------ session */

    public function logout(Request $request): JsonResponse
    {
        $ctx = Ctx::get();
        Audit::log('auth.logout', 'Session', $ctx->user->id);
        Sessions::revoke($ctx->session);

        $response = response()->json(['ok' => true]);
        foreach (Sessions::clearCookies() as $cookie) {
            $response->withCookie($cookie);
        }

        return $response;
    }

    /**
     * Re-authentication for sensitive approvals (must be within 10 minutes, section 4).
     * With OIDC the browser is sent back to the provider with prompt=login; in development the
     * confirmation itself refreshes the authentication time.
     */
    public function reauth(Request $request): JsonResponse
    {
        $ctx = Ctx::get();
        if (! config('portal.dev_login')) {
            $next = Oidc::safeNext($request->input('next'));

            return response()->json(['redirectUrl' => '/v1/auth/oidc/start?reauth=1&next='.rawurlencode($next)]);
        }
        if (! $request->boolean('confirm')) {
            Api::fail(400, 'VALIDATION_ERROR', 'Confirm your identity with the identity provider.');
        }
        $ctx->session->forceFill(['auth_time' => now()])->save();
        Audit::log('auth.reauthenticate', 'Session', $ctx->user->id);

        return response()->json(['authTime' => Api::ts($ctx->session->auth_time), 'proof' => 'reauth_'.$ctx->session->id]);
    }

    /* ------------------------------------------------------------ helpers */

    private function devOnly(): void
    {
        if (! config('portal.dev_login')) {
            Api::notFound();
        }
    }

    private function blockedReason(User $user): ?string
    {
        if ($user->status !== 'ACTIVE') {
            return 'Account '.strtolower($user->status);
        }
        $employee = Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->first();
        if ($employee !== null && $employee->employment_status !== 'ACTIVE') {
            return 'Employee '.strtolower($employee->employment_status);
        }

        return null;
    }

    private function establishSession(User $user, Request $request): JsonResponse
    {
        $blocked = $this->blockedReason($user);
        if ($blocked !== null) {
            Ctx::setOrganization($user->organization_id);
            Audit::log('auth.login', 'Session', $user->id, ['result' => 'DENIED', 'reason' => $blocked, 'actorType' => 'USER', 'actorId' => $user->id, 'actorLabel' => $user->email]);
            Api::forbidden($user->status === 'SUSPENDED' ? 'This account is suspended. Contact HR.' : 'This account is not active.');
        }

        [$session, $token, $csrf] = Sessions::start($user, $request);
        $user->forceFill(['last_login' => now()])->save();
        Ctx::get()->actAs($user, $session);
        Audit::log('auth.login', 'Session', $user->id);

        $response = response()->json(Me::dto());
        foreach (Sessions::cookies($token, $csrf, $session->expires_at) as $cookie) {
            $response->withCookie($cookie);
        }

        return $response;
    }

    private function backToLogin(string $error): RedirectResponse
    {
        return redirect()->away(config('portal.portal_url').'/login?error='.rawurlencode($error))->withoutCookie(self::OIDC_STATE_COOKIE);
    }
}
