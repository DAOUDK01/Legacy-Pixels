<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Enum/check constraints for states, non-negative durations and valid ranges, and append-only
 * protection for evidence tables (specification sections 16 and 20). PostgreSQL only — SQLite is
 * used for local development and tests, where the application layer enforces the same rules.
 */
return new class extends Migration
{
    /** @var array<string,array<string,string>> table => [constraint name => expression] */
    private array $checks = [
        'users' => ['users_status_chk' => "status IN ('INVITED','ACTIVE','SUSPENDED','OFFBOARDED')"],
        'employees' => ['employees_status_chk' => "employment_status IN ('INVITED','ACTIVE','SUSPENDED','OFFBOARDED')"],
        'projects' => [
            'projects_state_chk' => "state IN ('DRAFT','ACTIVE','ON_HOLD','COMPLETED','ARCHIVED','CANCELLED')",
            'projects_dates_chk' => 'planned_end >= planned_start',
        ],
        'tasks' => [
            'tasks_state_chk' => "state IN ('DRAFT','ASSIGNED','IN_PROGRESS','SUBMITTED','REVISION_REQUESTED','APPROVED','COMPLETED','BLOCKED','CANCELLED')",
            'tasks_priority_chk' => "priority IN ('LOW','MEDIUM','HIGH','URGENT')",
            'tasks_points_chk' => 'baseline_points >= 0',
        ],
        'task_dependencies' => ['task_dependencies_no_self_chk' => 'predecessor_id <> successor_id'],
        'submissions' => ['submissions_state_chk' => "state IN ('DRAFT','SUBMITTED','SUPERSEDED')", 'submissions_sequence_chk' => 'sequence >= 1'],
        'review_decisions' => [
            'review_decisions_decision_chk' => "decision IN ('APPROVE','REQUEST_REVISION')",
            'review_decisions_quality_chk' => 'weighted_quality IS NULL OR (weighted_quality >= 0 AND weighted_quality <= 100)',
        ],
        'media_assets' => ['media_assets_state_chk' => "state IN ('INITIATED','RECEIVING','SCANNING','TRANSFERRING','AVAILABLE','FAILED','QUARANTINED','EXPIRED','DELETED')"],
        'work_logs' => ['work_logs_status_chk' => "status IN ('SUBMITTED','APPROVED','REJECTED')", 'work_logs_duration_chk' => 'duration_minutes >= 0'],
        'attendance_events' => ['attendance_events_kind_chk' => "kind IN ('CHECK_IN','BREAK_START','BREAK_END','CHECK_OUT')"],
        'attendance_corrections' => ['attendance_corrections_status_chk' => "status IN ('PROPOSED','MANAGER_VALIDATED','APPROVED','REJECTED')"],
        'leave_requests' => [
            'leave_requests_status_chk' => "status IN ('DRAFT','PENDING','APPROVED','REJECTED','WITHDRAWN','CANCELLED')",
            'leave_requests_range_chk' => 'end_date >= start_date',
        ],
        'leave_ledger' => ['leave_ledger_type_chk' => "entry_type IN ('ACCRUAL','ENTITLEMENT','CARRYOVER','USE','RESERVE','ADJUSTMENT','REVERSAL')"],
        'overtime_requests' => ['overtime_requests_status_chk' => "status IN ('PENDING','MANAGER_RECOMMENDED','PAYROLL_VALIDATED','REJECTED','FLAGGED')"],
        'devices' => ['devices_status_chk' => "status IN ('PENDING','ACTIVE','REVOKED')"],
        'tracking_sessions' => ['tracking_sessions_state_chk' => "state IN ('STOPPED','STARTING','ACTIVE','PAUSED','IDLE')"],
        'score_snapshots' => [
            'score_snapshots_status_chk' => "status IN ('PROVISIONAL','FINAL','DISPUTED','OVERRIDDEN')",
            'score_snapshots_score_chk' => 'weighted_score IS NULL OR (weighted_score >= 0 AND weighted_score <= 100)',
        ],
        'compensation_profiles' => [
            'compensation_profiles_basis_chk' => "basis IN ('MONTHLY','HOURLY')",
            'compensation_profiles_rate_chk' => 'base_rate >= 0',
            'compensation_profiles_range_chk' => 'effective_to IS NULL OR effective_to >= effective_from',
        ],
        'payroll_runs' => ['payroll_runs_state_chk' => "state IN ('DRAFT','UNDER_REVIEW','LOCKED','EXPORTED','PAID')"],
        'pay_components' => [
            'pay_components_category_chk' => "category IN ('BASE','BONUS','OVERTIME','DEDUCTION','ADJUSTMENT')",
            'pay_components_status_chk' => "status IN ('PROPOSED','APPROVED','REJECTED')",
            'pay_components_amount_chk' => 'amount >= 0',
            'pay_components_separation_chk' => 'approved_by IS NULL OR approved_by <> proposed_by OR category = \'BASE\'',
        ],
        'assets' => ['assets_state_chk' => "state IN ('AVAILABLE','ASSIGNED','RETURN_REQUESTED','RETURNED','MAINTENANCE','RETIRED')"],
        'policy_versions' => ['policy_versions_status_chk' => "status IN ('DRAFT','PENDING_APPROVAL','APPROVED','SUPERSEDED')"],
        'audit_events' => ['audit_events_result_chk' => "result IN ('SUCCESS','DENIED','FAILED')"],
    ];

    /** Tables whose rows must never be updated or deleted through normal application access. */
    private array $appendOnly = ['audit_events', 'task_events', 'project_events', 'leave_ledger', 'payroll_approvals'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->checks as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
            }
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lp_forbid_mutation() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'Table % is append-only', TG_TABLE_NAME USING ERRCODE = 'insufficient_privilege';
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        foreach ($this->appendOnly as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION lp_forbid_mutation()");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->appendOnly as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only ON {$table}");
        }
        DB::unprepared('DROP FUNCTION IF EXISTS lp_forbid_mutation()');
        foreach ($this->checks as $table => $constraints) {
            foreach (array_keys($constraints) as $name) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
            }
        }
    }
};
