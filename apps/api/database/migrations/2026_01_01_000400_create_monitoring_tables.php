<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Authorized activity tracking: devices, sessions, ingested events, coverage gaps and screenshots
 * (specification sections 10–12, 22). No keystrokes, clipboard, message text, audio or webcam data
 * is ever stored; URLs are reduced to a domain. Image bytes never live in PostgreSQL or Redis.
 */
require_once __DIR__.'/../PartialUnique.php';

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index(); // bound employee
            $t->string('hostname');
            $t->string('agent_version')->default('');
            $t->string('status')->default('PENDING'); // PENDING | ACTIVE | REVOKED
            $t->text('public_key')->nullable();
            $t->string('credential_hash', 64)->nullable()->unique();
            $t->timestampTz('enrolled_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->string('revoked_reason')->nullable();
            $t->timestampTz('last_seen')->nullable();
            $t->unsignedInteger('policy_version')->default(0);
            $t->unsignedBigInteger('next_seq')->default(1); // next expected event sequence
            $t->timestampsTz();
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('enrollment_codes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->string('code_hash', 64)->unique(); // single use, short lived (proposed 10 minutes)
            $t->timestampTz('expires_at');
            $t->timestampTz('used_at')->nullable();
            $t->timestampsTz();
        });

        Schema::create('tracking_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('employee_id')->index();
            $t->uuid('device_id')->index();
            $t->uuid('task_id')->nullable();
            $t->string('state')->default('STARTING'); // STOPPED | STARTING | ACTIVE | PAUSED | IDLE
            $t->boolean('offline')->default(false); // connectivity flag, not permission to track
            // Development/demo only: a session started from the portal with no real agent behind it.
            $t->boolean('simulated')->default(false);
            $t->timestampTz('started_at');
            $t->timestampTz('ended_at')->nullable();
            $t->string('stop_reason')->nullable();
            $t->timestampTz('authorization_expires_at'); // session lease
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('paused_at')->nullable();
            $t->unsignedInteger('policy_version')->default(0);
            // Mutually exclusive minutes bounded by the authorized session.
            $t->unsignedInteger('active_minutes')->default(0);
            $t->unsignedInteger('idle_minutes')->default(0);
            $t->unsignedInteger('paused_minutes')->default(0);
            $t->unsignedInteger('unknown_minutes')->default(0);
            $t->unsignedInteger('screenshot_count')->default(0);
            $t->unsignedInteger('pending_uploads')->default(0);
            $t->timestampsTz();
            $t->index(['employee_id', 'started_at']);
            $t->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
            $t->foreign('device_id')->references('id')->on('devices')->restrictOnDelete();
        });
        // One accepted (not ended) session per employee; a takeover explicitly closes the prior one.
        PartialUnique::create('tracking_sessions', 'tracking_sessions_one_open', ['employee_id'], 'ended_at IS NULL');

        // High volume: partition by event month in PostgreSQL after pilot sizing (section 20).
        Schema::create('activity_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('device_id');
            $t->uuid('session_id')->index();
            $t->string('event_id', 64); // agent-generated id; unique per device prevents duplication
            $t->unsignedBigInteger('seq');
            $t->string('kind'); // APP_INTERVAL | DOMAIN_INTERVAL | IDLE_INTERVAL | URL_UNAVAILABLE | HEARTBEAT
            $t->timestampTz('start_at');
            $t->unsignedBigInteger('duration_ms')->default(0);
            $t->string('app')->nullable();    // executable name only; never command lines
            $t->string('domain')->nullable(); // domain only; path/query/fragment stripped
            $t->timestampTz('received_at');   // recorded independently by the server
            $t->string('reconciliation_status')->default('ACCEPTED'); // ACCEPTED | QUARANTINED
            $t->timestampTz('retention_until')->nullable();
            $t->unique(['device_id', 'event_id']);
            $t->index(['session_id', 'start_at']);
        });

        Schema::create('coverage_gaps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('session_id')->index();
            $t->timestampTz('start_at');
            $t->timestampTz('end_at');
            // HEARTBEAT_TIMEOUT | SEQUENCE_GAP | CLOCK_SKEW | SPOOL_FULL | LEASE_EXPIRED
            $t->string('reason');
            $t->timestampsTz();
        });

        Schema::create('screenshots', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('session_id')->index();
            $t->uuid('employee_id')->index();
            $t->timestampTz('capture_at');
            $t->uuid('media_id')->nullable(); // null when suppressed: the marker keeps time/reason, not the image
            $t->string('suppression_reason')->nullable();
            $t->string('monitor')->default('');
            $t->boolean('restricted')->default(false);
            $t->text('restrict_request_reason')->nullable();
            $t->timestampTz('restrict_requested_at')->nullable();
            $t->string('restrict_outcome')->nullable();
            $t->timestampTz('retention_until')->nullable();
            $t->timestampsTz();
            $t->index(['employee_id', 'capture_at']);
        });

        // Candidate idle intervals an employee may label (meeting, offline work...). Absence of input
        // does not establish absence of work.
        Schema::create('idle_labels', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->uuid('session_id')->index();
            $t->timestampTz('start_at');
            $t->timestampTz('end_at');
            $t->string('label')->nullable(); // MEETING | OFFLINE_WORK | BREAK | OTHER
            $t->string('note')->nullable();
            $t->uuid('labelled_by')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        foreach (['idle_labels', 'screenshots', 'coverage_gaps', 'activity_events', 'tracking_sessions', 'enrollment_codes', 'devices'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
