<?php

namespace App\Domain\Admin;

use App\Models\Employee;
use Illuminate\Support\Str;

/** Small lookups shared by the administration controllers and services. */
final class Lookup
{
    /** Ids arrive from URLs, queries and bodies: anything that is not a UUID can never match a record. */
    public static function uuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }

    /** @return array<string,string> employee id => display name (current organization) */
    public static function employeeNames(): array
    {
        return Employee::withTrashed()->pluck('display_name', 'id')->all();
    }

    /** SQL LIKE pattern for a case-insensitive "contains" (use with LOWER(col) LIKE ? ESCAPE '!'). */
    public static function contains(string $needle): string
    {
        return '%'.self::escapeLike($needle).'%';
    }

    /** SQL LIKE pattern for a case-insensitive prefix match. */
    public static function prefix(string $needle): string
    {
        return self::escapeLike($needle).'%';
    }

    private static function escapeLike(string $needle): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($needle));
    }
}
