<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Productivity scores and payroll (specification sections 13, 14, 22).
 * Money is numeric(18,4) + ISO currency; never floating point. Locked runs, approvals and payslips
 * are immutable snapshots: reopening creates a new revision, paid snapshots never mutate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('score_snapshots', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('period_start');
            $t->date('period_end');
            $t->json('components'); // five components with numerators, denominators, applicability
            $t->decimal('coverage_weight', 4, 2)->default(0);
            $t->decimal('weighted_score', 5, 1)->nullable();
            $t->string('status')->default('PROVISIONAL'); // PROVISIONAL | FINAL | DISPUTED | OVERRIDDEN
            $t->unsignedInteger('formula_version')->default(1);
            $t->unsignedInteger('policy_version')->default(1);
            $t->timestampTz('computed_at');
            $t->json('override')->nullable(); // {score, reason, evidence, by, at}; the original score is preserved
            $t->timestampsTz();
            $t->unique(['employee_id', 'period_start', 'period_end']);
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('score_evidence', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('snapshot_id')->index();
            $t->string('component', 1); // A | O | Q | D | L
            $t->decimal('numerator', 14, 2)->nullable();
            $t->decimal('denominator', 14, 2)->nullable();
            $t->string('source_type');
            $t->uuid('source_id')->nullable();
            $t->unsignedInteger('source_version')->nullable();
            $t->string('label')->nullable();
            $t->timestampsTz();
            $t->foreign('snapshot_id')->references('id')->on('score_snapshots')->cascadeOnDelete();
        });

        Schema::create('score_disputes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('snapshot_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('component', 1)->nullable();
            $t->text('reason');
            $t->string('status')->default('OPEN'); // OPEN | UNDER_REVIEW | UPHELD | REJECTED
            $t->text('resolution')->nullable();
            $t->uuid('reviewer_id')->nullable();
            $t->timestampTz('resolved_at')->nullable();
            $t->timestampsTz();
            $t->foreign('snapshot_id')->references('id')->on('score_snapshots')->restrictOnDelete();
        });

        Schema::create('compensation_profiles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('basis'); // MONTHLY | HOURLY
            $t->decimal('base_rate', 18, 4);
            $t->string('currency', 3);
            $t->string('proration')->default('CALENDAR_DAY'); // CALENDAR_DAY | SCHEDULED_PAID_MINUTE
            $t->unsignedInteger('policy_version')->default(1);
            $t->uuid('approved_by')->nullable();
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('payroll_periods', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('label');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('timezone');
            $t->string('currency', 3);
            $t->string('state')->default('OPEN'); // OPEN | CLOSED
            $t->timestampsTz();
            $t->unique(['organization_id', 'start_date', 'end_date']);
        });

        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('period_id')->index();
            $t->unsignedInteger('revision')->default(1);
            $t->string('state')->default('DRAFT'); // DRAFT | UNDER_REVIEW | LOCKED | EXPORTED | PAID
            $t->uuid('prepared_by'); // employee id; a preparer cannot approve their own batch
            $t->string('input_hash', 80);
            $t->json('totals'); // {gross, deductions, net, currency, employees}
            $t->timestampTz('locked_at')->nullable();
            $t->timestampTz('exported_at')->nullable();
            $t->timestampTz('paid_at')->nullable();
            $t->string('payment_reference')->nullable(); // external reference; the portal never initiates payment
            $t->json('owner_exceptions')->nullable(); // recorded exception for the owner's own payroll line
            $t->uuid('reopened_from_id')->nullable();
            $t->text('reopen_reason')->nullable();
            $t->timestampTz('superseded_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz();
            $t->unique(['period_id', 'revision']);
            $t->foreign('period_id')->references('id')->on('payroll_periods')->restrictOnDelete();
        });

        Schema::create('payroll_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('run_id')->index();
            $t->uuid('employee_id')->index();
            $t->uuid('compensation_profile_id')->nullable();
            $t->json('wage_snapshot')->nullable();       // frozen wage profile(s) used
            $t->json('attendance_snapshot')->nullable(); // frozen attendance inputs
            $t->unsignedInteger('scheduled_minutes')->default(0);
            $t->unsignedInteger('payable_minutes')->default(0);
            $t->decimal('gross', 18, 4)->default(0);
            $t->decimal('deductions', 18, 4)->default(0);
            $t->decimal('net', 18, 4)->default(0);
            $t->json('exceptions')->nullable();
            $t->timestampsTz();
            $t->unique(['run_id', 'employee_id']);
            $t->foreign('run_id')->references('id')->on('payroll_runs')->restrictOnDelete();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('pay_components', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('line_id')->index();
            $t->string('category'); // BASE | BONUS | OVERTIME | DEDUCTION | ADJUSTMENT
            $t->string('description');
            $t->string('quantity')->nullable();
            $t->decimal('unit_rate', 18, 4)->nullable();
            $t->decimal('amount', 18, 4); // positive; the sign derives from the category
            $t->string('status')->default('PROPOSED'); // PROPOSED | APPROVED | REJECTED
            $t->uuid('proposed_by'); // employee id
            $t->uuid('approved_by')->nullable(); // must differ from the proposer
            $t->text('evidence')->nullable(); // authorization / basis; mandatory for deductions
            $t->uuid('correction_of')->nullable(); // linkage to the original line/component
            $t->string('ot_rate_basis')->nullable(); // FULL_RATE | PREMIUM_ONLY — prevents double counting
            $t->text('decision_reason')->nullable();
            $t->timestampsTz();
            $t->foreign('line_id')->references('id')->on('payroll_lines')->restrictOnDelete();
        });

        Schema::create('payroll_approvals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('run_id')->unique(); // a run locks once
            $t->uuid('owner_id'); // employee id
            $t->string('input_hash', 80); // exact batch hash approved
            $t->json('totals');
            $t->timestampTz('auth_time'); // re-authentication time
            $t->timestampTz('approved_at');
            $t->text('reason');
            $t->timestampsTz();
            $t->foreign('run_id')->references('id')->on('payroll_runs')->restrictOnDelete();
        });

        Schema::create('payroll_exports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('run_id')->index();
            $t->uuid('exported_by'); // employee id
            $t->string('format')->default('CSV'); // CSV | PDF
            $t->string('watermark')->nullable();
            $t->timestampTz('exported_at');
            $t->timestampTz('expires_at');
            $t->timestampsTz();
            $t->foreign('run_id')->references('id')->on('payroll_runs')->restrictOnDelete();
        });

        Schema::create('payslips', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('run_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('period_label');
            $t->string('currency', 3);
            $t->json('lines'); // [{category, description, amount}]
            $t->decimal('gross', 18, 4);
            $t->decimal('deductions', 18, 4);
            $t->decimal('net', 18, 4);
            $t->uuid('approval_id');
            $t->timestampTz('published_at');
            $t->timestampTz('withdrawn_at')->nullable(); // only for unpaid runs that were reopened
            $t->timestampsTz();
            $t->unique(['run_id', 'employee_id']);
            $t->foreign('run_id')->references('id')->on('payroll_runs')->restrictOnDelete();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['payslips', 'payroll_exports', 'payroll_approvals', 'pay_components', 'payroll_lines', 'payroll_runs', 'payroll_periods', 'compensation_profiles', 'score_disputes', 'score_evidence', 'score_snapshots'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
