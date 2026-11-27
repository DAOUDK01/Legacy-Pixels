<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class EnrollmentCode extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'enrollment_codes';

    /** Canonical form the employee types into the agent: upper-case "XXXX-XXXX". */
    public static function normalize(string $code): string
    {
        $plain = preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?? '';

        return strlen($plain) === 8 ? substr($plain, 0, 4).'-'.substr($plain, 4) : $plain;
    }

    /** Only this SHA-256 is stored; the code itself is shown to the employee once and never persisted. */
    public static function hashFor(string $code): string
    {
        return hash('sha256', self::normalize($code));
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
