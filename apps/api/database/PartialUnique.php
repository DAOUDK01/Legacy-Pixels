<?php

use Illuminate\Support\Facades\DB;

/**
 * "At most one active row" guarantees as a partial unique index on PostgreSQL and SQLite, or — on
 * MySQL/MariaDB, which have no partial indexes — as a unique index over a generated marker column
 * that is 1 for active rows and NULL otherwise (NULLs never collide in a unique index).
 *
 * The marker column is always named `uniq_marker` and is never serialized to API clients.
 */
final class PartialUnique
{
    /**
     * @param  list<string>  $columns  columns that must be unique among active rows
     * @param  string  $activeWhen  SQL condition identifying an active row
     */
    public static function create(string $table, string $index, array $columns, string $activeWhen): void
    {
        $cols = implode(', ', $columns);
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN uniq_marker TINYINT GENERATED ALWAYS AS (CASE WHEN {$activeWhen} THEN 1 ELSE NULL END) STORED");
            DB::statement("CREATE UNIQUE INDEX {$index} ON {$table} ({$cols}, uniq_marker)");

            return;
        }
        DB::statement("CREATE UNIQUE INDEX {$index} ON {$table} ({$cols}) WHERE {$activeWhen}");
    }
}
