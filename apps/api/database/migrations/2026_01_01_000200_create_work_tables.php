<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery: projects, tasks, submissions, reviews, work logs and media references
 * (specification sections 5–7, 17–18, 21–22). History tables are append-only; approved work,
 * credits and decisions are never deleted (restrict on delete).
 */
require_once __DIR__.'/../PartialUnique.php';

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('code');
            $t->string('name');
            $t->text('brief')->nullable();
            $t->string('external_reference')->nullable(); // descriptive only; no CRM
            $t->uuid('manager_id')->index();
            $t->string('state')->default('DRAFT'); // DRAFT | ACTIVE | ON_HOLD | COMPLETED | ARCHIVED | CANCELLED
            $t->date('planned_start');
            $t->date('planned_end');
            $t->timestampTz('archived_at')->nullable();
            $t->string('state_before_archive')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->uuid('created_by')->nullable();
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->index(['organization_id', 'state']);
            $t->foreign('manager_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('project_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('project_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('project_role')->default('MEMBER');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->timestampsTz();
            $t->foreign('project_id')->references('id')->on('projects')->restrictOnDelete();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('project_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('project_id')->index();
            $t->string('transition');
            $t->uuid('actor_id')->nullable(); // employee id
            $t->string('from_state')->nullable();
            $t->string('to_state');
            $t->text('reason')->nullable();
            $t->timestampTz('occurred_at');
            $t->unsignedInteger('resulting_version');
            $t->foreign('project_id')->references('id')->on('projects')->restrictOnDelete();
        });

        Schema::create('tasks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('project_id')->index();
            $t->string('title');
            $t->text('brief')->nullable();
            $t->json('acceptance_checklist')->nullable(); // [{id,label}]
            $t->uuid('assignee_id')->nullable()->index(); // one accountable assignee (release one)
            $t->uuid('reviewer_id')->nullable()->index();
            // DRAFT | ASSIGNED | IN_PROGRESS | SUBMITTED | REVISION_REQUESTED | APPROVED | COMPLETED | BLOCKED | CANCELLED
            $t->string('state')->default('DRAFT');
            $t->string('resume_state')->nullable();
            $t->json('blocker')->nullable(); // {reason, responsibleParty}
            $t->string('priority')->default('MEDIUM'); // LOW | MEDIUM | HIGH | URGENT
            $t->decimal('baseline_points', 10, 2)->default(0);
            $t->unsignedInteger('estimate_minutes')->nullable();
            $t->string('no_estimate_reason')->nullable();
            $t->timestampTz('baseline_due_at');
            $t->timestampTz('due_at');
            $t->unsignedInteger('baseline_version')->default(1);
            $t->unsignedInteger('rubric_version')->default(1);
            $t->timestampTz('actual_start_at')->nullable();
            $t->string('credit_disposition')->nullable(); // recorded on cancellation
            $t->unsignedInteger('version')->default(1);
            $t->uuid('created_by')->nullable();
            $t->timestampsTz();
            $t->index(['organization_id', 'state', 'due_at']);
            $t->foreign('project_id')->references('id')->on('projects')->restrictOnDelete();
            $t->foreign('assignee_id')->references('id')->on('employees')->restrictOnDelete();
            $t->foreign('reviewer_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('task_dependencies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('predecessor_id')->index();
            $t->uuid('successor_id')->index();
            $t->string('type')->default('BLOCKS');
            $t->timestampsTz();
            $t->unique(['predecessor_id', 'successor_id']);
            $t->foreign('predecessor_id')->references('id')->on('tasks')->restrictOnDelete();
            $t->foreign('successor_id')->references('id')->on('tasks')->restrictOnDelete();
        });

        Schema::create('task_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('task_id')->index();
            $t->string('transition');
            $t->uuid('actor_id')->nullable(); // employee id
            $t->string('from_state')->nullable();
            $t->string('to_state');
            $t->text('reason')->nullable();
            $t->timestampTz('occurred_at');
            $t->unsignedInteger('resulting_version');
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
        });

        Schema::create('task_baseline_revisions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('task_id')->index();
            $t->unsignedInteger('baseline_version');
            $t->decimal('points_before', 10, 2)->nullable();
            $t->decimal('points_after', 10, 2)->nullable();
            $t->timestampTz('due_before')->nullable();
            $t->timestampTz('due_after')->nullable();
            $t->uuid('assignee_before')->nullable();
            $t->uuid('assignee_after')->nullable();
            $t->text('reason');
            $t->uuid('approver_id')->nullable(); // employee id
            $t->timestampTz('effective_at');
            $t->timestampsTz();
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
        });

        Schema::create('task_comments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('task_id')->index();
            $t->uuid('author_id'); // employee id
            $t->text('body');
            $t->uuid('anchor_submission_id')->nullable();
            $t->uuid('anchor_media_id')->nullable();
            $t->timestampTz('edited_at')->nullable();
            $t->json('edit_history')->nullable(); // [{body, editedAt}] — edits preserve history
            $t->timestampsTz();
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
        });

        Schema::create('media_assets', function (Blueprint $t) {
            $t->uuid('id')->primary(); // logical identity; Drive ids are references only
            $t->uuid('organization_id')->index();
            $t->string('category'); // PROJECT_OUTPUT | PROJECT_REFERENCE | SCREENSHOT | HR_DOCUMENT | PAYSLIP | EXPORT
            $t->string('name');
            $t->string('mime_type');
            $t->unsignedBigInteger('size_bytes'); // expected (declared) size
            $t->unsignedBigInteger('actual_size')->nullable();
            $t->string('sha256', 64)->nullable(); // independently computed
            // INITIATED | RECEIVING | SCANNING | TRANSFERRING | AVAILABLE | FAILED | QUARANTINED | EXPIRED | DELETED
            $t->string('state')->default('INITIATED');
            $t->string('scan_result')->nullable(); // CLEAN | INFECTED | PENDING
            $t->string('drive_id')->nullable();
            $t->string('file_id')->nullable();
            $t->string('parent_id')->nullable();
            $t->uuid('uploader_id')->nullable()->index(); // employee id
            $t->string('owner_type')->nullable(); // owning resource, e.g. task | submission | session | employee
            $t->uuid('owner_id')->nullable();
            $t->timestampTz('retention_until')->nullable();
            $t->string('last_error')->nullable();
            $t->timestampTz('deleted_at')->nullable(); // tombstone; rows are never hard-deleted
            $t->timestampsTz();
            $t->index(['organization_id', 'category', 'state']);
            $t->index(['owner_type', 'owner_id']);
        });

        Schema::create('upload_intents', function (Blueprint $t) {
            $t->uuid('id')->primary(); // application upload id (never a Google session URI)
            $t->uuid('organization_id')->index();
            $t->uuid('media_id')->index();
            $t->uuid('task_id')->nullable();
            $t->uuid('submission_id')->nullable();
            $t->unsignedBigInteger('offset_bytes')->default(0); // verified offset
            $t->unsignedBigInteger('chunk_bytes');
            $t->string('client_hash', 64)->nullable();
            $t->timestampTz('expires_at');
            $t->uuid('attempt_id')->nullable();
            $t->text('transfer_ref')->nullable(); // encrypted, short-lived resumable session reference
            $t->string('last_error')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->uuid('created_by')->nullable(); // employee id
            $t->timestampsTz();
            $t->foreign('media_id')->references('id')->on('media_assets')->restrictOnDelete();
        });

        Schema::create('media_tickets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('media_id')->index();
            $t->uuid('user_id'); // audience-bound
            $t->string('token_hash', 64)->unique();
            $t->timestampTz('expires_at');
            $t->timestampTz('used_at')->nullable();
            $t->timestampsTz();
        });

        Schema::create('task_attachments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('task_id')->index();
            $t->uuid('media_id');
            $t->string('purpose')->default('REFERENCE');
            $t->uuid('added_by')->nullable();
            $t->timestampTz('removed_at')->nullable(); // permissioned tombstone, not history deletion
            $t->uuid('removed_by')->nullable();
            $t->timestampsTz();
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
            $t->foreign('media_id')->references('id')->on('media_assets')->restrictOnDelete();
        });

        Schema::create('submissions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('task_id')->index();
            $t->unsignedInteger('sequence'); // monotonically increasing version per task
            $t->uuid('author_id'); // employee id
            $t->text('summary')->nullable();
            $t->string('state')->default('DRAFT'); // DRAFT | SUBMITTED | SUPERSEDED
            $t->json('work_log_ids')->nullable();
            $t->timestampTz('submitted_at')->nullable();
            $t->timestampTz('frozen_at')->nullable();
            $t->timestampsTz();
            $t->unique(['task_id', 'sequence']);
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
        });

        Schema::create('submission_files', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('submission_id')->index();
            $t->uuid('media_id')->index();
            $t->string('purpose')->default('OUTPUT');
            $t->unsignedInteger('display_order')->default(0);
            $t->timestampsTz();
            $t->unique(['submission_id', 'media_id']);
            $t->foreign('submission_id')->references('id')->on('submissions')->restrictOnDelete();
            $t->foreign('media_id')->references('id')->on('media_assets')->restrictOnDelete();
        });

        Schema::create('review_decisions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('submission_id')->unique(); // a decision can never overwrite an earlier one
            $t->uuid('task_id')->index();
            $t->uuid('reviewer_id'); // employee id
            $t->string('decision'); // APPROVE | REQUEST_REVISION
            $t->boolean('rejected')->default(false);
            $t->json('checklist')->nullable();
            $t->json('rubric_scores')->nullable();
            $t->json('rubric_comments')->nullable();
            $t->unsignedInteger('rubric_version');
            $t->decimal('weighted_quality', 5, 2)->nullable();
            $t->text('feedback')->nullable();
            $t->timestampTz('decided_at');
            $t->timestampsTz();
            $t->foreign('submission_id')->references('id')->on('submissions')->restrictOnDelete();
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
        });

        Schema::create('approval_credits', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('task_id')->index();
            $t->unsignedInteger('baseline_version');
            $t->uuid('submission_id');
            $t->uuid('credited_employee_id')->index();
            $t->decimal('points', 10, 2);
            $t->uuid('reversal_of')->nullable();
            $t->timestampTz('reversed_at')->nullable();
            $t->timestampTz('credited_at');
            $t->timestampsTz();
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
            $t->foreign('submission_id')->references('id')->on('submissions')->restrictOnDelete();
        });
        // Output is credited once per task baseline: at most one active (non-reversed) credit.
        PartialUnique::create('approval_credits', 'approval_credits_one_active', ['task_id', 'baseline_version'], 'reversed_at IS NULL AND reversal_of IS NULL');

        Schema::create('work_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->uuid('task_id')->index();
            $t->date('business_date');
            $t->timestampTz('start_at')->nullable();
            $t->timestampTz('end_at')->nullable();
            $t->unsignedInteger('duration_minutes');
            $t->text('description');
            $t->string('source')->default('MANUAL'); // MANUAL | AGENT_LINKED | MEETING | OFFLINE_WORK
            $t->string('status')->default('SUBMITTED'); // SUBMITTED | APPROVED | REJECTED
            $t->unsignedInteger('approved_minutes')->nullable();
            $t->uuid('reviewer_id')->nullable();
            $t->string('decision_reason')->nullable();
            $t->uuid('correction_of')->nullable();
            $t->timestampsTz();
            $t->index(['employee_id', 'business_date']);
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
            $t->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['work_logs', 'approval_credits', 'review_decisions', 'submission_files', 'submissions', 'task_attachments', 'media_tickets', 'upload_intents', 'media_assets', 'task_comments', 'task_baseline_revisions', 'task_events', 'task_dependencies', 'tasks', 'project_events', 'project_members', 'projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
