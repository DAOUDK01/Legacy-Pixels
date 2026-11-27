<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One "action.resource:scope" grant of a role; synced from config/rbac.php by `rbac:sync`. */
class RolePermission extends Model
{
    protected $table = 'role_permissions';

    public $timestamps = false;

    protected $guarded = [];
}
