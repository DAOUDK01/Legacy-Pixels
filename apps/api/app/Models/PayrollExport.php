<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Api;

class PayrollExport extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'payroll_exports';

    protected function casts(): array
    {
        return [
            'exported_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** Export history entry as it appears on a run. */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'at' => Api::ts($this->exported_at),
            'by' => $this->exported_by,
            'format' => $this->format,
            'expiresAt' => Api::ts($this->expires_at),
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
