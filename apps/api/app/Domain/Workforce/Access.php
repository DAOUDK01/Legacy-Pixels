<?php

namespace App\Domain\Workforce;

use App\Models\Employee;
use App\Support\Authz;
use App\Support\Ctx;

/** Small authorization and lookup helpers shared by the Workforce services. */
final class Access
{
    /** True when $managerId manages a team the employee belongs to, or is their direct manager. */
    public static function isManagerOf(?string $managerId, ?string $employeeId): bool
    {
        if ($managerId === null || $employeeId === null) {
            return false;
        }

        return in_array($employeeId, Authz::managedEmployeeIds($managerId), true);
    }

    /** Display name of an employee of the current organization ("Unknown" when absent). */
    public static function name(?string $employeeId): string
    {
        if ($employeeId === null) {
            return 'Unknown';
        }
        $ctx = Ctx::get();

        return $ctx->memo["workforce:name:$employeeId"] ??= (string) (Employee::withTrashed()->whereKey($employeeId)->value('display_name') ?? 'Unknown');
    }

    /**
     * @param  iterable<string|null>  $employeeIds
     * @return array<string,string> employee id => display name
     */
    public static function names(iterable $employeeIds): array
    {
        $ids = [];
        foreach ($employeeIds as $id) {
            if ($id !== null) {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        return Employee::withTrashed()->whereIn('id', array_keys($ids))->pluck('display_name', 'id')->all();
    }
}
