<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identity, organization and access control (specification sections 3, 4, 21).
 * Every business table carries organization_id; UUID primary keys are server-generated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('timezone')->default('Asia/Karachi'); // IANA
            $t->string('payroll_currency', 3)->default('PKR'); // ISO 4217
            $t->string('status')->default('ACTIVE');
            $t->unsignedInteger('active_policy_version')->default(1);
            $t->json('settings')->nullable(); // operational switches (agent kill switch, drive status...)
            $t->timestampsTz();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('provider_issuer')->nullable();
            $t->string('provider_subject')->nullable();
            $t->string('email'); // normalized lower-case
            $t->string('display_name')->nullable(); // for accounts without an employee record (e.g. an external auditor)
            $t->string('status')->default('INVITED'); // INVITED | ACTIVE | SUSPENDED | OFFBOARDED
            $t->timestampTz('last_login')->nullable();
            $t->boolean('mfa_enrolled')->default(false);
            $t->timestampsTz();
            $t->unique(['organization_id', 'email']);
            // Link by provider subject + organization, not e-mail alone.
            $t->unique(['organization_id', 'provider_issuer', 'provider_subject'], 'users_org_issuer_subject_unique');
        });

        Schema::create('auth_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->string('token_hash', 64)->unique();
            $t->string('csrf_hash', 64);
            $t->timestampTz('auth_time');
            $t->timestampTz('last_activity_at');
            $t->timestampTz('expires_at');
            $t->timestampTz('revoked_at')->nullable();
            $t->string('ip', 64)->nullable();
            $t->string('user_agent')->nullable();
            $t->timestampsTz();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('teams', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('name');
            $t->uuid('manager_employee_id')->nullable()->index();
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'name']);
        });

        Schema::create('employees', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('user_id')->nullable()->unique(); // nullable during invitation
            $t->string('employee_code');
            $t->string('display_name');
            $t->string('title')->default('');
            $t->uuid('team_id')->nullable()->index(); // primary team
            $t->uuid('manager_id')->nullable()->index();
            $t->string('work_email');
            $t->string('work_phone')->nullable();
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->string('employment_status')->default('INVITED'); // INVITED | ACTIVE | SUSPENDED | OFFBOARDED
            $t->string('timezone')->default('Asia/Karachi');
            $t->string('avatar_color', 9)->default('#64748b');
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'employee_code']);
            $t->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('team_memberships', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('team_id')->index();
            $t->uuid('employee_id')->index();
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->timestampsTz();
            $t->foreign('team_id')->references('id')->on('teams')->restrictOnDelete();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        // Private HR fields live behind a separate permission boundary (section 15).
        Schema::create('employee_private_profiles', function (Blueprint $t) {
            $t->uuid('employee_id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('legal_name');
            $t->string('emergency_contact_name')->nullable();
            $t->string('emergency_contact_phone')->nullable();
            $t->text('payment_reference')->nullable(); // encrypted at rest; only a masked value is ever serialized
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('employee_documents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('name');
            $t->string('category');
            $t->uuid('media_id')->nullable();
            $t->timestampTz('uploaded_at');
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->string('key')->primary(); // OWNER, ADMIN, HR, PAYROLL, MANAGER, REVIEWER, EMPLOYEE, AUDITOR
            $t->string('label');
            $t->boolean('privileged')->default(false);
        });

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('role')->index();
            $t->string('permission'); // action.resource:scope
            $t->unique(['role', 'permission']);
        });

        Schema::create('role_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('user_id')->index();
            $t->string('role');
            $t->string('scope_type')->default('organization'); // organization | team | project | self
            $t->uuid('scope_id')->nullable();
            $t->date('valid_from');
            $t->date('valid_to')->nullable();
            $t->uuid('approved_by')->nullable(); // user id
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz();
            $t->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        // Explicit additional capabilities (e.g. evidence or compensation access for an administrator or
        // auditor) and time-limited, reasoned emergency access. Audited; never implied by a role.
        Schema::create('capability_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('user_id')->index();
            $t->string('permission');
            $t->date('valid_from');
            $t->date('valid_to')->nullable();
            $t->string('reason');
            $t->boolean('emergency')->default(false);
            $t->uuid('approved_by')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('invitations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('email');
            $t->string('role');
            $t->uuid('team_id')->nullable();
            $t->uuid('employee_id')->nullable();
            $t->string('token_hash', 64)->nullable()->unique();
            $t->timestampTz('expires_at');
            $t->string('status')->default('PENDING'); // PENDING | ACCEPTED | EXPIRED | REVOKED
            $t->uuid('created_by')->nullable();
            $t->timestampTz('accepted_at')->nullable();
            $t->timestampsTz();
            $t->index(['organization_id', 'email']);
        });
    }

    public function down(): void
    {
        foreach (['invitations', 'capability_grants', 'role_assignments', 'role_permissions', 'roles', 'employee_documents', 'employee_private_profiles', 'team_memberships', 'employees', 'teams', 'auth_sessions', 'users', 'organizations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
