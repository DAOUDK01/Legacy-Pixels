<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../PartialUnique.php';

/**
 * Soft deletes for the editable registers: projects, tasks, teams, employees, shift templates,
 * holidays, assets and policy versions. A deleted row keeps its id so history (task events, payroll
 * lines, attendance, audit) still resolves it; lists, pickers and new work no longer show it.
 *
 * Natural keys that people re-use after a delete (team name, project code, holiday date, asset tag)
 * become unique among live rows only — a partial unique index on PostgreSQL/SQLite, a generated
 * marker column on MariaDB/MySQL (see database/PartialUnique.php).
 */
return new class extends Migration
{
    private const TABLES = ['projects', 'tasks', 'teams', 'employees', 'shift_templates', 'holidays', 'assets', 'policy_versions'];

    /** table => [old unique index, new live-only unique index, columns] */
    private const LIVE_UNIQUE = [
        'teams' => ['teams_organization_id_name_unique', 'teams_live_name_unique', ['organization_id', 'name']],
        'projects' => ['projects_organization_id_code_unique', 'projects_live_code_unique', ['organization_id', 'code']],
        'holidays' => ['holidays_organization_id_date_unique', 'holidays_live_date_unique', ['organization_id', 'date']],
        'assets' => ['assets_organization_id_asset_tag_unique', 'assets_live_tag_unique', ['organization_id', 'asset_tag']],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestampTz('deleted_at')->nullable()->index();
            });
        }

        foreach (self::LIVE_UNIQUE as $table => [$old, $new, $columns]) {
            Schema::table($table, function (Blueprint $t) use ($old) {
                $t->dropUnique($old);
            });
            PartialUnique::create($table, $new, $columns, 'deleted_at IS NULL');
        }
    }

    public function down(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        foreach (self::LIVE_UNIQUE as $table => [$old, $new, $columns]) {
            if ($mysql) {
                DB::statement("DROP INDEX {$new} ON {$table}");
                DB::statement("ALTER TABLE {$table} DROP COLUMN uniq_marker");
            } else {
                DB::statement("DROP INDEX {$new}");
            }
            Schema::table($table, function (Blueprint $t) use ($old, $columns) {
                $t->unique($columns, $old);
            });
        }

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex($table.'_deleted_at_index');
                $t->dropColumn('deleted_at');
            });
        }
    }
};
