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
        ];
        if ($ctx->employee !== null) {
            $out['employee'] = $ctx->employee->toApi();
        }

        return $out;
    }
}
