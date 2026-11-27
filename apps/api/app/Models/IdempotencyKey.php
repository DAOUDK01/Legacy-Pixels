<?php

namespace App\Models;

class IdempotencyKey extends BaseModel
{
    protected $table = 'idempotency_keys';

    protected function casts(): array
    {
        return [
            'response' => 'array',
            'expires_at' => 'datetime',
            'status_code' => 'integer',
        ];
    }
}
