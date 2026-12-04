<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../PartialUnique.php';

/**
 * A task's due date is optional: a task without one is never overdue, sorts after dated tasks and is
 * not a dated commitment in any scoring period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->timestampTz('baseline_due_at')->nullable()->change();
            $t->timestampTz('due_at')->nullable()->change();
        });

        // SQLite rebuilds a table on ->change() and loses partial-index conditions: the earlier
        // planned_end change turned the live-only project code index into a plain unique index.
        // Restore it so a soft-deleted project's code (e.g. GENERAL) can be used again.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS projects_live_code_unique');
            PartialUnique::create('projects', 'projects_live_code_unique', ['organization_id', 'code'], 'deleted_at IS NULL');
        }
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->timestampTz('baseline_due_at')->nullable(false)->change();
            $t->timestampTz('due_at')->nullable(false)->change();
        });
    }
};
