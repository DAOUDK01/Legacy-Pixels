<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workforce: shifts, attendance, corrections, leave ledger and overtime
 * (specification sections 8, 9, 22). Attendance events and the leave ledger are append-only.
 * Durations are integer minutes; timestamps are UTC with business dates stored separately.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_templates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('name');
            $t->string('timezone'); // IANA
            $t->string('local_start', 5); // HH:mm
            $t->string('local_end', 5);   // HH:mm (may cross midnight; the shift belongs to its start date)
            $t->json('weekdays'); // [0..6], 0 = Sunday
            $t->unsignedInteger('paid_break_minutes')->default(0);
            $t->unsignedInteger('unpaid_break_minutes')->default(0);
            $t->unsignedInteger('grace_minutes')->default(0);
            $t->unsignedInteger('policy_version')->default(1);
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz();
        });

        Schema::create('shift_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('shift_template_id')->index();
            $t->uuid('team_id')->nullable()->index();
            $t->uuid('employee_id')->nullable()->index(); // an employee assignment overrides the team's
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->timestampsTz();
            $t->foreign('shift_template_id')->references('id')->on('shift_templates')->restrictOnDelete();
        });

        Schema::create('holidays', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->date('date');
            $t->string('name');
            $t->timestampsTz();
            $t->unique(['organization_id', 'date']);
        });

        Schema::create('shift_instances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('business_date');
            $t->uuid('shift_template_id');
            $t->timestampTz('scheduled_start'); // resolved from the local schedule with the IANA timezone
            $t->timestampTz('scheduled_end');
            $t->unsignedInteger('eligible_minutes');
            $t->json('adjustments')->nullable(); // holiday / leave adjustments
            $t->unsignedInteger('schedule_version')->default(1);
            $t->timestampsTz();
            $t->unique(['employee_id', 'business_date', 'shift_template_id'], 'shift_instances_emp_date_template_unique');
        });

        Schema::create('attendance_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('kind'); // CHECK_IN | BREAK_START | BREAK_END | CHECK_OUT
            $t->timestampTz('occurred_at'); // event time (device or web)
            $t->timestampTz('received_at'); // independent server receipt
            $t->string('source'); // WEB | MANUAL | AGENT | CORRECTION
            $t->uuid('device_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->uuid('correction_id')->nullable(); // set on events inserted by an approved correction; originals are never changed
            $t->json('flags')->nullable();
            $t->timestampsTz();
            $t->index(['employee_id', 'occurred_at']);
            $t->unique(['employee_id', 'idempotency_key']);
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('attendance_corrections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('business_date');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampTz('proposed_check_in')->nullable();
            $t->timestampTz('proposed_check_out')->nullable();
            $t->text('reason');
            $t->string('status')->default('PROPOSED'); // PROPOSED | MANAGER_VALIDATED | APPROVED | REJECTED
            $t->uuid('manager_decision_by')->nullable(); // employee id
            $t->timestampTz('manager_decision_at')->nullable();
            $t->uuid('hr_decision_by')->nullable();
            $t->timestampTz('hr_decision_at')->nullable();
            $t->text('decision_reason')->nullable();
            $t->boolean('affects_locked_payroll')->default(false);
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        // Materialized daily summary; the transactional events remain authoritative (section 16).
        Schema::create('daily_attendance', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('business_date');
            $t->string('shift_name')->nullable();
            $t->timestampTz('scheduled_start')->nullable();
            $t->timestampTz('scheduled_end')->nullable();
            $t->timestampTz('check_in')->nullable();
            $t->timestampTz('check_out')->nullable();
            $t->timestampTz('provisional_end')->nullable(); // auto-close; never approved pay evidence
            $t->unsignedInteger('break_minutes')->default(0);
            $t->unsignedInteger('scheduled_minutes')->default(0); // eligible scheduled paid minutes
            $t->unsignedInteger('credited_minutes')->default(0);
            $t->unsignedInteger('tracked_minutes')->default(0);
            $t->unsignedInteger('overtime_minutes')->default(0);
            // PRESENT | LATE | ABSENT | LEAVE | HOLIDAY | INCOMPLETE | UNKNOWN | OFF
            $t->string('status')->default('UNKNOWN');
            $t->boolean('provisional')->default(false);
            $t->json('flags')->nullable();
            $t->json('source_revision_ids')->nullable();
            $t->timestampTz('computed_at')->nullable();
            $t->timestampsTz();
            $t->unique(['employee_id', 'business_date']);
            $t->index(['organization_id', 'business_date']);
        });

        Schema::create('leave_types', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('name');
            $t->boolean('allow_negative')->default(false);
            $t->boolean('requires_document')->default(false);
            $t->boolean('paid')->default(true);
            $t->timestampsTz();
        });

        Schema::create('leave_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->uuid('type_id');
            $t->date('start_date');
            $t->date('end_date');
            $t->unsignedInteger('partial_minutes')->nullable();
            $t->unsignedInteger('requested_minutes');
            $t->text('note')->nullable(); // restricted to HR and the employee
            $t->boolean('has_document')->default(false);
            $t->uuid('document_media_id')->nullable();
            // DRAFT | PENDING | APPROVED | REJECTED | WITHDRAWN | CANCELLED
            $t->string('status')->default('DRAFT');
            $t->uuid('manager_decision_by')->nullable();
            $t->string('manager_decision')->nullable(); // RECOMMEND | NOT_RECOMMENDED
            $t->timestampTz('manager_decision_at')->nullable();
            $t->text('manager_decision_reason')->nullable();
            $t->uuid('hr_decision_by')->nullable();
            $t->string('hr_decision')->nullable(); // APPROVED | REJECTED | CANCELLED
            $t->timestampTz('hr_decision_at')->nullable();
            $t->text('hr_decision_reason')->nullable();
            $t->timestampsTz();
            $t->index(['employee_id', 'start_date', 'end_date']);
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
            $t->foreign('type_id')->references('id')->on('leave_types')->restrictOnDelete();
        });

        // Never store only a mutable balance: the balance is the sum of ledger deltas.
        Schema::create('leave_ledger', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->uuid('type_id')->index();
            $t->uuid('request_id')->nullable()->index();
            $t->integer('delta_minutes');
            // ACCRUAL | ENTITLEMENT | CARRYOVER | USE | RESERVE | ADJUSTMENT | REVERSAL
            $t->string('entry_type');
            $t->date('effective_date');
            $t->unsignedInteger('policy_version')->default(1);
            $t->string('note')->nullable();
            $t->uuid('reversal_of')->nullable();
            $t->uuid('created_by')->nullable();
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
            $t->foreign('type_id')->references('id')->on('leave_types')->restrictOnDelete();
        });

        Schema::create('overtime_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('date');
            $t->uuid('task_id')->nullable();
            $t->unsignedInteger('requested_minutes')->default(0);
            $t->unsignedInteger('actual_minutes')->nullable();   // from verified attendance, not screenshot counts
            $t->unsignedInteger('approved_minutes')->nullable(); // approval of payable minutes (separate from approval to work)
            $t->text('reason');
            // PENDING | MANAGER_RECOMMENDED | PAYROLL_VALIDATED | REJECTED | FLAGGED
            $t->string('status')->default('PENDING');
            $t->boolean('approval_to_work')->nullable();
            $t->string('rate_basis')->nullable(); // FULL_RATE | PREMIUM_ONLY
            $t->string('multiplier')->nullable(); // organization-configured; never a hardcoded statutory rate
            $t->boolean('unscheduled')->default(false);
            $t->uuid('manager_decision_by')->nullable();
            $t->uuid('payroll_decision_by')->nullable();
            $t->text('decision_reason')->nullable();
            $t->unsignedInteger('policy_version')->nullable();
            $t->string('rule_reference')->nullable(); // jurisdiction/rule reference approved by the organization
            $t->json('evidence')->nullable();
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['overtime_requests', 'leave_ledger', 'leave_requests', 'leave_types', 'daily_attendance', 'attendance_corrections', 'attendance_events', 'shift_instances', 'holidays', 'shift_assignments', 'shift_templates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
