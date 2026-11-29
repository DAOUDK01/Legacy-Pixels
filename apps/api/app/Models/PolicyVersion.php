<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Versioned policy; historical records keep the version they were created under. */
class PolicyVersion extends BaseModel
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'policy_versions';

    protected array $apiHidden = ['created_by', 'approval_rationale', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'effective_from' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** Latest APPROVED version of a policy type for the current organization. */
    public static function approved(string $type): ?self
    {
        return static::query()->where('type', $type)->where('status', 'APPROVED')->orderByDesc('version')->first();
    }

    /** A config value from the approved policy of a type, or the default. */
    public static function value(string $type, string $key, mixed $default = null): mixed
    {
        return static::approved($type)?->config[$key] ?? $default;
    }
}
