<?php

namespace App\Models;

/** Transactional outbox record (see App\Support\Outbox). */
class OutboxEvent extends BaseModel
{
    protected $table = 'outbox_events';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
