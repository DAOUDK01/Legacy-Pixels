<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Assets, policies, notifications, audit and platform tables
 * (specification sections 15, 16, 19, 22, 23).
 */
require_once __DIR__.'/../PartialUnique.php';

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('asset_tag');
            $t->string('serial')->default('');
            $t->string('type');
            $t->string('model')->default('');
            $t->date('reference_date')->nullable();
            $t->string('condition')->default('GOOD'); // NEW | GOOD | FAIR | DAMAGED
            // AVAILABLE | ASSIGNED | RETURN_REQUESTED | RETURNED | MAINTENANCE | RETIRED
            $t->string('state')->default('AVAILABLE');
            $t->uuid('assigned_employee_id')->nullable()->index();
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'asset_tag']);
        });

        Schema::create('asset_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('asset_id')->index();
            $t->uuid('employee_id')->index();
            $t->timestampTz('issued_at');
            $t->timestampTz('returned_at')->nullable();
            $t->string('issue_condition')->default('');
            $t->string('return_condition')->nullable();
            $t->timestampTz('acknowledged_at')->nullable();
            $t->uuid('issued_by')->nullable();
            $t->timestampsTz();
            $t->foreign('asset_id')->references('id')->on('assets')->restrictOnDelete();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });
        // An asset cannot have two active custodians.
        PartialUnique::create('asset_assignments', 'asset_assignments_one_active', ['asset_id'], 'returned_at IS NULL');

        Schema::create('asset_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('asset_id')->index();
            $t->string('kind');
            $t->uuid('actor_id')->nullable(); // employee id
            $t->uuid('employee_id')->nullable();
            $t->text('note')->nullable();
            $t->timestampTz('occurred_at');
            $t->foreign('asset_id')->references('id')->on('assets')->restrictOnDelete();
        });

        // Loss/damage opens a review case — never an automatic payroll deduction.
        Schema::create('asset_cases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('asset_id')->index();
            $t->uuid('employee_id')->nullable();
            $t->text('description');
            $t->string('status')->default('OPEN');
            $t->uuid('opened_by')->nullable();
            $t->timestampTz('opened_at');
            $t->text('outcome')->nullable();
            $t->timestampsTz();
            $t->foreign('asset_id')->references('id')->on('assets')->restrictOnDelete();
        });

        Schema::create('policy_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            // MONITORING | ATTENDANCE | LEAVE | OVERTIME | COMPENSATION | RETENTION | SCORING
            $t->string('type');
            $t->unsignedInteger('version');
            $t->string('title');
            $t->text('summary');
            $t->json('config');
            $t->date('effective_from');
            $t->string('status')->default('DRAFT'); // DRAFT | PENDING_APPROVAL | APPROVED | SUPERSEDED
            $t->uuid('created_by')->nullable();
            $t->uuid('approved_by')->nullable(); // employee id
            $t->timestampTz('approved_at')->nullable();
            $t->text('approval_rationale')->nullable();
            $t->timestampsTz();
            $t->unique(['organization_id', 'type', 'version']);
        });

        Schema::create('policy_acknowledgements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('policy_type');
            $t->unsignedInteger('version');
            $t->timestampTz('acknowledged_at');
            $t->string('notice_hash', 64)->nullable();
            $t->timestampsTz();
            $t->unique(['employee_id', 'policy_type', 'version'], 'policy_ack_unique');
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('user_id')->index();
            $t->string('kind');
            $t->string('title');
            $t->text('body');
            $t->string('href')->nullable();
            $t->boolean('mandatory')->default(false);
            $t->timestampTz('deliver_after')->nullable(); // held during the recipient's quiet hours
            $t->timestampTz('read_at')->nullable();       // per user; reading never approves anything
            $t->string('event_key')->nullable();          // outbox event id: de-duplicates retries
            $t->timestampsTz();
            $t->unique(['user_id', 'event_key']);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->uuid('organization_id')->index();
            $t->json('muted')->nullable();
            $t->json('quiet_hours')->nullable(); // {enabled, start, end}
            $t->boolean('email')->default(false);
            $t->timestampsTz();
        });

        Schema::create('audit_events', function (Blueprint $t) {
            $t->uuid('id')->primary(); // event_id
            $t->uuid('organization_id')->nullable()->index();
            $t->string('actor_type'); // USER | DEVICE | SERVICE
            $t->string('actor_id');
            $t->string('actor_label');
            $t->string('action');
            $t->string('target_type');
            $t->string('target_id');
            $t->timestampTz('occurred_at');
            $t->string('request_id');
            $t->text('reason')->nullable();
            $t->string('result')->default('SUCCESS'); // SUCCESS | DENIED | FAILED
            $t->json('change')->nullable(); // redacted before/after
            $t->index(['organization_id', 'occurred_at']);
            $t->index(['target_type', 'target_id']);
            $t->index('action');
        });

        Schema::create('outbox_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('type');
            $t->json('payload')->nullable();
            $t->string('status')->default('PENDING'); // PENDING | PROCESSED | DEAD
            $t->unsignedInteger('attempts')->default(0);
            $t->timestampTz('available_at');
            $t->timestampTz('processed_at')->nullable();
            $t->string('last_error', 600)->nullable();
            $t->timestampsTz();
            $t->index(['status', 'available_at']);
        });

        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('scope_hash', 64)->unique(); // principal + method + route + key
            $t->string('body_hash', 64);
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->json('response')->nullable();
            $t->timestampTz('expires_at')->index();
            $t->timestampsTz();
        });

        Schema::create('export_jobs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('kind'); // report | payroll
            $t->string('key')->nullable();
            $t->string('format')->default('CSV');
            $t->uuid('requested_by'); // user id
            $t->json('filters')->nullable();
            $t->unsignedInteger('row_count')->default(0);
            $t->string('filename');
            $t->timestampTz('expires_at');
            $t->timestampsTz();
        });

        // Legal/policy holds explicitly prevent automated purge (section 19).
        Schema::create('retention_holds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('target_type');
            $t->string('target_id')->nullable(); // null = all records of the type (optionally for one employee)
            $t->uuid('employee_id')->nullable();
            $t->text('reason');
            $t->uuid('placed_by')->nullable();
            $t->timestampTz('released_at')->nullable();
            $t->timestampsTz();
        });

        Schema::create('retention_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('category'); // screenshots | activity_events | exports | upload_spool ...
            $t->unsignedInteger('eligible')->default(0);
            $t->unsignedInteger('deleted')->default(0);
            $t->unsignedInteger('held')->default(0);
            $t->unsignedInteger('failed')->default(0);
            $t->string('status')->default('COMPLETED'); // COMPLETED | BLOCKED | FAILED
            $t->string('detail')->nullable();
            $t->timestampTz('ran_at');
            $t->timestampsTz();
        });

        Schema::create('backup_manifests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('kind'); // database | media
            $t->timestampTz('taken_at');
            $t->string('location');
            $t->string('sha256', 64)->nullable();
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->timestampTz('verified_at')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        foreach (['backup_manifests', 'retention_runs', 'retention_holds', 'export_jobs', 'idempotency_keys', 'outbox_events', 'audit_events', 'notification_preferences', 'notifications', 'policy_acknowledgements', 'policy_versions', 'asset_cases', 'asset_events', 'asset_assignments', 'assets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
