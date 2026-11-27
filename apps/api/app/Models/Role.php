<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Role catalogue (OWNER, ADMIN, HR, PAYROLL, MANAGER, REVIEWER, EMPLOYEE, AUDITOR). */
class Role extends Model
{
    protected $table = 'roles';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['privileged' => 'boolean'];
    }
}
