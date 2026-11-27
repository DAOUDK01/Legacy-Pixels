<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class NotificationPreference extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'notification_preferences';

    protected $primaryKey = 'user_id';

    protected function casts(): array
    {
        return [
            'muted' => 'array',
            'quiet_hours' => 'array',
            'email' => 'boolean',
        ];
    }
}
