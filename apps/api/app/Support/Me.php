<?php

namespace App\Support;

/** The `Me` payload: who the caller is, their roles and server-computed permissions. */
final class Me
{
    public static function dto(): array
    {
        $ctx = Ctx::get();
        $out = [
            'user' => $ctx->user->toApi(),
            'roles' => $ctx->roles,
            'permissions' => $ctx->permissions,
            'organization' => Ctx::org()->toApi(),
            'authTime' => Api::ts($ctx->session?->auth_time),
            'sessionExpiresAt' => Api::ts($ctx->session?->expires_at),
            // Set when an administrator created the login or reset the password: the portal asks for a new one.
            'mustChangePassword' => (bool) $ctx->user->must_change_password,
        ];
        if ($ctx->employee !== null) {
            $out['employee'] = $ctx->employee->toApi();
        }

        return $out;
    }
}
