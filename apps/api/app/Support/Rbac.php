<?php

namespace App\Support;

use App\Models\Role;
use App\Models\RolePermission;
use Illuminate\Support\Facades\DB;

/** Copies the role -> permission map from config/rbac.php into the database (idempotent). */
final class Rbac
{
    public static function sync(): int
    {
        return DB::transaction(function (): int {
            $count = 0;
            $privileged = config('rbac.privileged', []);
            foreach (config('rbac.roles', []) as $role => $permissions) {
                Role::query()->updateOrCreate(['key' => $role], [
                    'label' => config("rbac.labels.$role", $role),
                    'privileged' => in_array($role, $privileged, true),
                ]);
                RolePermission::query()->where('role', $role)->whereNotIn('permission', $permissions)->delete();
                $existing = RolePermission::query()->where('role', $role)->pluck('permission')->all();
                foreach (array_diff($permissions, $existing) as $permission) {
                    RolePermission::query()->create(['role' => $role, 'permission' => $permission]);
                }
                $count += count($permissions);
            }

            return $count;
        });
    }

    public static function label(string $role): string
    {
        return (string) config("rbac.labels.$role", $role);
    }

    public static function isPrivileged(string $role): bool
    {
        return in_array($role, config('rbac.privileged', []), true);
    }
}
