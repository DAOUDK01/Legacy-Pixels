<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Private HR fields behind employee.private.read; the payment reference is encrypted and only ever serialized masked. */
class EmployeePrivateProfile extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'employee_private_profiles';

    protected $primaryKey = 'employee_id';

    protected function casts(): array
    {
        return [
            'payment_reference' => 'encrypted',
        ];
    }

    public function maskedPaymentReference(): ?string
    {
        $value = $this->payment_reference;
        if ($value === null || $value === '') {
            return null;
        }
        $clean = preg_replace('/\s+/', '', (string) $value);

        return mb_substr($clean, 0, 2).'** **** **** '.mb_substr($clean, -4);
    }

    public function toApi(): array
    {
        return array_filter([
            'employeeId' => $this->employee_id,
            'legalName' => $this->legal_name,
            'emergencyContactName' => $this->emergency_contact_name,
            'emergencyContactPhone' => $this->emergency_contact_phone,
            'paymentReferenceMasked' => $this->maskedPaymentReference(),
        ], static fn ($v) => $v !== null);
    }
}
