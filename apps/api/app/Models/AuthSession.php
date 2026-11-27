<?php

namespace App\Models;

/** Server-side portal session; only the token hash is stored. */
class AuthSession extends BaseModel
{
    protected $table = 'auth_sessions';

    protected function casts(): array
    {
        return [
            'auth_time' => 'datetime',
            'last_activity_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
