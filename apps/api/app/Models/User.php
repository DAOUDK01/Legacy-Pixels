<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Portal identity linked to the OIDC provider subject (never by e-mail alone). */
class User extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'users';

    protected array $apiHidden = ['provider_issuer', 'provider_subject', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'last_login' => 'datetime',
            'mfa_enrolled' => 'boolean',
        ];
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class, 'user_id');
    }

    public function toApi(): array
    {
        $row = $this->baseApi();
        $row['mfaEnrolled'] = (bool) $this->mfa_enrolled;
        $employeeId = Employee::query()->withoutGlobalScopes()->where('user_id', $this->id)->value('id');
        if ($employeeId) {
            $row['employeeId'] = $employeeId;
        }

        return $row;
    }
}
