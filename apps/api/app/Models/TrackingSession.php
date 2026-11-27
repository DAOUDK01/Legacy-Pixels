<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Authorized tracking session; active/idle/paused/unknown minutes are mutually exclusive. */
class TrackingSession extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'tracking_sessions';

    protected array $apiHidden = ['last_heartbeat_at', 'paused_at', 'pause_windows', 'stop_reason', 'simulated', 'organization_id', 'created_at', 'updated_at'];

    /** States in which the agent holds authority to collect. */
    public const COLLECTING = ['ACTIVE', 'IDLE'];

    public function isOpen(): bool
    {
        return $this->state !== 'STOPPED';
    }

    public function isCollecting(): bool
    {
        return in_array($this->state, self::COLLECTING, true);
    }

    protected function casts(): array
    {
        return [
            'pause_windows' => 'array', // closed pauses [{from, to}]; the open one is paused_at
            'offline' => 'boolean',
            'simulated' => 'boolean',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'authorization_expires_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'paused_at' => 'datetime',
            'policy_version' => 'integer',
            'active_minutes' => 'integer',
            'idle_minutes' => 'integer',
            'paused_minutes' => 'integer',
            'unknown_minutes' => 'integer',
            'screenshot_count' => 'integer',
            'pending_uploads' => 'integer',
        ];
    }
}
