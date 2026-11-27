<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

class IdleLabel extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'idle_labels';

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
        ];
    }

    public function toApi(): array
    {
        return array_filter([
            'id' => $this->id,
            'sessionId' => $this->session_id,
            'start' => Api::ts($this->start_at),
            'end' => Api::ts($this->end_at),
            'label' => $this->label,
            'note' => $this->note,
        ], static fn ($v) => $v !== null);
    }
}
