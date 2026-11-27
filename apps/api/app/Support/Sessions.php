<?php

namespace App\Support;

use App\Models\AuthSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Server-side portal sessions (specification section 4): an opaque random token in a Secure, HttpOnly,
 * SameSite cookie; only its SHA-256 hash is stored. Idle timeout 30 minutes, absolute lifetime 12 hours
 * (both proposed/configurable). Logout and deactivation revoke sessions server-side immediately.
 * CSRF uses a per-session synchronizer token delivered in a readable cookie and echoed in X-CSRF-Token.
 */
final class Sessions
{
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{0:AuthSession,1:string,2:string} [session, raw token, raw csrf token] */
    public static function start(User $user, Request $request): array
    {
        $token = Str::random(64);
        $csrf = Str::random(40);
        $session = AuthSession::query()->create([
            'user_id' => $user->id,
            'token_hash' => self::hash($token),
            'csrf_hash' => self::hash($csrf),
            'auth_time' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addHours((int) config('portal.session.absolute_hours', 12)),
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);

        return [$session, $token, $csrf];
    }

    /** @return list<Cookie> */
    public static function cookies(string $token, string $csrf, Carbon $expiresAt): array
    {
        $cfg = config('portal.session');
        $minutes = max(1, (int) ceil(now()->diffInSeconds($expiresAt, false) / 60));

        return [
            cookie($cfg['cookie'], $token, $minutes, '/', $cfg['domain'], $cfg['secure'], true, false, $cfg['same_site']),
            // Readable by the portal's JavaScript so it can echo the value in X-CSRF-Token.
            cookie($cfg['csrf_cookie'], $csrf, $minutes, '/', $cfg['domain'], $cfg['secure'], false, false, $cfg['same_site']),
        ];
    }

    /** @return list<Cookie> */
    public static function clearCookies(): array
    {
        $cfg = config('portal.session');

        return [
            cookie($cfg['cookie'], '', -2628000, '/', $cfg['domain'], $cfg['secure'], true, false, $cfg['same_site']),
            cookie($cfg['csrf_cookie'], '', -2628000, '/', $cfg['domain'], $cfg['secure'], false, false, $cfg['same_site']),
        ];
    }

    /** Find the live session for the request cookie, or null (unknown, revoked, expired or idle). */
    public static function resolve(Request $request): ?AuthSession
    {
        $token = $request->cookie(config('portal.session.cookie'));
        if (! is_string($token) || $token === '') {
            return null;
        }
        $session = AuthSession::query()->where('token_hash', self::hash($token))->first();
        if ($session === null || $session->revoked_at !== null) {
            return null;
        }
        $idle = (int) config('portal.session.idle_minutes', 30);
        if ($session->expires_at->isPast() || $session->last_activity_at->diffInSeconds(now()) > $idle * 60) {
            $session->forceFill(['revoked_at' => now()])->save();

            return null;
        }

        return $session;
    }

    public static function touch(AuthSession $session): void
    {
        // Avoid a write on every request: refresh at most once a minute.
        if ($session->last_activity_at->diffInSeconds(now()) >= 60) {
            $session->forceFill(['last_activity_at' => now()])->save();
        }
    }

    public static function revoke(AuthSession $session): void
    {
        if ($session->revoked_at === null) {
            $session->forceFill(['revoked_at' => now()])->save();
        }
    }

    /** Revoke every session of a user (deactivation, suspension, offboarding). */
    public static function revokeAllForUser(string $userId): int
    {
        return AuthSession::query()->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }
}
