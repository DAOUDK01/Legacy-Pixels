<?php

namespace App\Models;

/** The single tenant (release one). Operational switches live in `settings`. */
class Organization extends BaseModel
{
    protected $table = 'organizations';

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'active_policy_version' => 'integer',
        ];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'payrollCurrency' => $this->payroll_currency,
            'status' => $this->status,
            'activePolicyVersion' => (int) $this->active_policy_version,
        ];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    public function putSetting(string $key, mixed $value): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, $key, $value);
        $this->settings = $settings;
        $this->save();
    }
}
