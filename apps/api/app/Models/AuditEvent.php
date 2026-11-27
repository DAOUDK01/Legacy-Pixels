<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToOrganization;

/** Append-only audit event written in the same transaction as the change it records. */
class AuditEvent extends BaseModel
{
    use BelongsToOrganization, AppendOnly;

    protected $table = 'audit_events';

    public $timestamps = false;

    protected array $apiHidden = ['organization_id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'change' => 'array',
        ];
    }
}
