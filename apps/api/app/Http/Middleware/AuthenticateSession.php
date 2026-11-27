<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use App\Models\User;
use App\Support\Api;
use App\Support\Ctx;
use App\Support\Sessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates browser requests from the session cookie and builds the security context.
 * Inactive employees and non-active users are denied even if their token has not expired (section 3),
 * and unsafe methods must carry the session's CSRF token (section 4).
 */
class AuthenticateSession
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        $session = Sessions::resolve($request);
        if ($session === null) {
            Api::fail(401, 'AUTH_REQUIRED', 'Please sign in.');
        }

        $user = User::query()->withoutGlobalScopes()->find($session->user_id);
        $employee = $user ? Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->first() : null;
        if ($user === null || $user->status !== 'ACTIVE' || ($employee !== null && $employee->employment_status !== 'ACTIVE')) {
            Sessions::revoke($session);
            Api::fail(401, 'AUTH_REQUIRED', 'Your account is not active.');
        }

        if (! in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            $token = (string) $request->header('X-CSRF-Token', '');
            if ($token === '' || ! hash_equals((string) $session->csrf_hash, Sessions::hash($token))) {
                Api::fail(403, 'FORBIDDEN', 'Your session could not be verified. Refresh the page and try again.');
            }
        }

        Ctx::get()->actAs($user, $session);
        Sessions::touch($session);

        return $next($request);
    }
}
