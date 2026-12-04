<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Portal identity linked to the OIDC provider subject (never by e-mail alone). */
class User extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'users';

    /** Never include credential material in arrays/JSON (audit payloads, debugging). */
    protected $hidden = ['password'];

    protected array $apiHidden = ['provider_issuer', 'provider_subject', 'password', 'password_changed_at', 'failed_logins', 'locked_until', 'must_change_password', 'organization_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'last_login' => 'datetime',
            'mfa_enrolled' => 'boolean',
            'must_change_password' => 'boolean',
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
