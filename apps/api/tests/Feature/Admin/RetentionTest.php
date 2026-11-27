<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityEvent;
use App\Models\AuditEvent;
use App\Models\ExportJob;
use App\Models\IdempotencyKey;
use App\Models\MediaAsset;
use App\Models\Notification;
use App\Models\PolicyVersion;
use App\Models\RetentionHold;
use App\Models\RetentionRun;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use Database\Seeders\Demo;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Retention: blocked until the RETENTION policy is approved, then purges per the approved periods,
 * honours holds, tombstones metadata and records every run (specification sections 11, 19, 29).
 */
class RetentionTest extends TestCase
{
    private const BROKER = 'App\\Domain\\Media\\StorageBroker';

    /** @var list<string> media ids the storage layer was asked to delete */
    private array $deletedBytes = [];

    private function approveRetention(array $config = ['screenshotsDays' => 30, 'rawEventsDays' => 90, 'exportsHours' => 24]): void
    {
        PolicyVersion::query()->withoutGlobalScopes()->whereKey($this->id('pol-ret-1'))->update(['status' => 'APPROVED', 'config' => json_encode($config)]);
    }

    /** Replace the storage layer so no test touches a disk; optionally fail for some media ids. */
    private function fakeStorage(array $failFor = []): void
    {
        if (! interface_exists(self::BROKER)) {
            return;
        }
        $broker = Mockery::mock(self::BROKER);
        $broker->shouldReceive('delete')->andReturnUsing(function (MediaAsset $media) use ($failFor): void {
            if (in_array($media->id, $failFor, true)) {
                throw new \RuntimeException('provider unavailable');
            }
            $this->deletedBytes[] = $media->id;
        });
        $this->app->instance(self::BROKER, $broker);
    }

    private function screenshot(string $persona, int $daysAgo, bool $withImage = true, ?string $sessionId = null): Screenshot
    {
        $capture = now()->subDays($daysAgo);
        $media = $withImage ? MediaAsset::query()->create([
            'organization_id' => Demo::org(), 'category' => 'SCREENSHOT', 'name' => 'capture.png', 'mime_type' => 'image/png', 'size_bytes' => 1000,
            'actual_size' => 1000, 'state' => 'AVAILABLE', 'scan_result' => 'CLEAN', 'uploader_id' => $this->emp($persona), 'owner_type' => 'session',
        ]) : null;

        return Screenshot::query()->create([
            'organization_id' => Demo::org(), 'session_id' => $sessionId ?? (string) Str::uuid(), 'employee_id' => $this->emp($persona), 'capture_at' => $capture,
            'media_id' => $media?->id, 'suppression_reason' => $withImage ? null : 'Excluded application in foreground', 'monitor' => 'Display 1',
        ]);
    }

    private function trackingSession(string $persona, int $daysAgo): TrackingSession
    {
        $start = now()->subDays($daysAgo);

        return TrackingSession::query()->create([
            'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'device_id' => $this->id("dev-$persona"), 'state' => 'STOPPED',
            'started_at' => $start, 'ended_at' => $start->copy()->addHours(8), 'authorization_expires_at' => $start,
        ]);
    }

    private function event(string $sessionId, int $daysAgo, string $persona = 'ali'): ActivityEvent
    {
        return ActivityEvent::query()->create([
            'organization_id' => Demo::org(), 'device_id' => $this->id("dev-$persona"), 'session_id' => $sessionId, 'event_id' => (string) Str::uuid(), 'seq' => random_int(1000, 999999),
            'kind' => 'APP_INTERVAL', 'start_at' => now()->subDays($daysAgo), 'duration_ms' => 60000, 'app' => 'figma.exe', 'received_at' => now()->subDays($daysAgo),
        ]);
    }

    private function export(int $hoursAgo, ?string $requestedBy = null): ExportJob
    {
        $created = now()->subHours($hoursAgo);
        $job = ExportJob::query()->create([
            'organization_id' => Demo::org(), 'kind' => 'report', 'key' => 'workload', 'format' => 'CSV', 'requested_by' => $requestedBy ?? $this->usr('ayesha'),
            'filters' => [], 'row_count' => 3, 'filename' => 'workload.csv', 'expires_at' => $created->copy()->addHours(24),
        ]);
        ExportJob::query()->withoutGlobalScopes()->whereKey($job->id)->update(['created_at' => $created]);

        return $job;
    }

    private function rule(array $summary, string $category): array
    {
        return collect($summary['rules'])->firstWhere('category', $category);
    }

    /* ------------------------------------------------------------ overview */

    public function test_overview_is_blocked_until_the_retention_policy_is_approved(): void
    {
        $this->screenshot('ali', 45);
        $summary = $this->as('bilal')->getApi('/admin/retention')->assertOk();
        $summary->assertJsonPath('policyApproved', false)->assertJsonPath('policyStatus', 'DRAFT')
            ->assertJsonPath('blockedReason', 'Retention jobs and production release are blocked until the retention policy is approved by the owner.')
            ->assertJsonPath('activeHolds', 0)->assertJsonMissingPath('lastRunAt');
        $this->assertSame(['Screenshots', 'Raw app/domain/idle events', 'Temporary exports', 'HR documents', 'Approved attendance & payroll'], array_column($summary->json('rules'), 'category'));
        $this->assertSame(['category' => 'Screenshots', 'period' => '30 days', 'eligible' => 1, 'held' => 0], $this->rule($summary->json(), 'Screenshots'));
        $this->assertSame('90 days', $this->rule($summary->json(), 'Raw app/domain/idle events')['period']);
        $this->assertSame('24 hours', $this->rule($summary->json(), 'Temporary exports')['period']);
        // Records without an approved schedule are never offered for purge.
        $this->assertSame(0, $this->rule($summary->json(), 'HR documents')['eligible']);
        $this->assertGreaterThan(0, $this->rule($summary->json(), 'HR documents')['held']);
        $this->assertSame(2, $this->rule($summary->json(), 'Approved attendance & payroll')['held']);

        $this->as('ayesha')->getApi('/admin/retention')->assertOk();
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/retention'), 403, 'FORBIDDEN');
        }
    }

    public function test_overview_uses_the_approved_periods_and_counts_holds(): void
    {
        $this->approveRetention(['screenshotsDays' => 10, 'rawEventsDays' => 20, 'exportsHours' => 6]);
        $old = $this->screenshot('ali', 12);
        $this->screenshot('fatima', 12);
        $this->screenshot('ali', 5);
        RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'Screenshot', 'target_id' => $old->id, 'reason' => 'Dispute DSP-9']);

        $summary = $this->as('ayesha')->getApi('/admin/retention')->assertOk()->json();
        $this->assertTrue($summary['policyApproved']);
        $this->assertArrayNotHasKey('blockedReason', $summary);
        $this->assertSame(1, $summary['activeHolds']);
        $this->assertSame(['category' => 'Screenshots', 'period' => '10 days', 'eligible' => 1, 'held' => 1], $this->rule($summary, 'Screenshots'));
        $this->assertSame('20 days', $this->rule($summary, 'Raw app/domain/idle events')['period']);
        $this->assertSame('6 hours', $this->rule($summary, 'Temporary exports')['period']);
    }

    /* ------------------------------------------------------------ retention:run */

    public function test_run_is_blocked_and_recorded_while_no_retention_policy_is_approved(): void
    {
        $this->fakeStorage();
        $shot = $this->screenshot('ali', 400);
        $session = $this->trackingSession('ali', 400);
        $event = $this->event($session->id, 400);
        $export = $this->export(500);

        $this->artisan('retention:run')->expectsOutputToContain('BLOCKED')->assertExitCode(1);

        $runs = RetentionRun::query()->withoutGlobalScopes()->get();
        $this->assertCount(1, $runs);
        $this->assertSame(['all', 'BLOCKED', 0], [$runs[0]->category, $runs[0]->status, $runs[0]->deleted]);
        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'retention.run')->first();
        $this->assertSame(['DENIED', 'SERVICE', $runs[0]->id], [$audit->result, $audit->actor_type, $audit->target_id]);

        // Nothing was purged.
        $this->assertNotNull($shot->fresh()->media_id);
        $this->assertSame('AVAILABLE', MediaAsset::query()->withoutGlobalScopes()->find($shot->media_id)->state);
        $this->assertNotNull(ActivityEvent::query()->withoutGlobalScopes()->find($event->id));
        $this->assertNotNull(ExportJob::query()->withoutGlobalScopes()->find($export->id));
        $this->assertSame([], $this->deletedBytes);
    }

    public function test_dry_run_reports_without_deleting_or_recording(): void
    {
        $this->approveRetention();
        $this->fakeStorage();
        $shot = $this->screenshot('ali', 45);

        $this->artisan('retention:run --dry-run')->expectsOutputToContain('dry run')->assertExitCode(0);

        $this->assertNotNull($shot->fresh()->media_id);
        $this->assertSame(0, RetentionRun::query()->withoutGlobalScopes()->count());
        $this->assertSame([], $this->deletedBytes);

        // A dry run of a blocked job records nothing either.
        PolicyVersion::query()->withoutGlobalScopes()->whereKey($this->id('pol-ret-1'))->update(['status' => 'DRAFT']);
        $this->artisan('retention:run --dry-run')->assertExitCode(1);
        $this->assertSame(0, RetentionRun::query()->withoutGlobalScopes()->count());
    }

    public function test_approved_run_purges_expired_records_and_honours_holds(): void
    {
        $this->approveRetention();
        $this->fakeStorage();

        // Screenshots: two expired, one expired but held, one already suppressed, one still within retention.
        $expired = $this->screenshot('ali', 31);
        $expired2 = $this->screenshot('fatima', 60);
        $held = $this->screenshot('usman', 45);
        $marker = $this->screenshot('ali', 90, false);
        $recent = $this->screenshot('ali', 29);
        RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'Screenshot', 'target_id' => $held->id, 'reason' => 'Evidence in dispute']);

        // Raw activity: expired, expired but held (employee-wide hold), and recent.
        $aliSession = $this->trackingSession('ali', 100);
        $fatimaSession = $this->trackingSession('fatima', 100);
        $oldEvents = [$this->event($aliSession->id, 100), $this->event($aliSession->id, 91)];
        $heldEvent = $this->event($fatimaSession->id, 120, 'fatima');
        $recentEvent = $this->event($aliSession->id, 89);
        $seededEvents = ActivityEvent::query()->withoutGlobalScopes()->count() - 4;
        RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'Employee', 'employee_id' => $this->emp('fatima'), 'reason' => 'Legal hold LH-2']);

        // Fatima's expired screenshot is now covered by the employee-wide hold as well.
        // Exports and idempotency keys.
        $oldExport = $this->export(30);
        $freshExport = $this->export(2);
        $heldExport = $this->export(48);
        RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'ExportJob', 'target_id' => $heldExport->id, 'reason' => 'Audit request']);
        $staleKey = IdempotencyKey::query()->create(['scope_hash' => hash('sha256', 'stale'), 'body_hash' => hash('sha256', 'b'), 'expires_at' => now()->subHour()]);
        $liveKey = IdempotencyKey::query()->create(['scope_hash' => hash('sha256', 'live'), 'body_hash' => hash('sha256', 'b'), 'expires_at' => now()->addHour()]);

        $this->artisan('retention:run')->assertExitCode(0);

        // Expired screenshot: bytes removed through the storage layer, media tombstoned, row kept as a marker.
        $purged = $expired->fresh();
        $this->assertNull($purged->media_id);
        $this->assertSame('Retention expired', $purged->suppression_reason);
        $this->assertTrue($purged->capture_at->equalTo($expired->capture_at->startOfSecond()) || $purged->capture_at->diffInSeconds($expired->capture_at) < 1);
        $media = MediaAsset::query()->withoutGlobalScopes()->find($expired->media_id);
        $this->assertSame('DELETED', $media->state);
        $this->assertNotNull($media->deleted_at);
        if (interface_exists(self::BROKER)) {
            $this->assertSame([$expired->media_id], $this->deletedBytes);
        }
        // Held items are counted, never purged.
        foreach ([$held, $expired2] as $kept) {
            $this->assertSame($kept->media_id, $kept->fresh()->media_id);
            $this->assertSame('AVAILABLE', MediaAsset::query()->withoutGlobalScopes()->find($kept->media_id)->state);
        }
        $this->assertSame('Excluded application in foreground', $marker->fresh()->suppression_reason);
        $this->assertNotNull($recent->fresh()->media_id);

        foreach ($oldEvents as $event) {
            $this->assertNull(ActivityEvent::query()->withoutGlobalScopes()->find($event->id));
        }
        $this->assertNotNull(ActivityEvent::query()->withoutGlobalScopes()->find($heldEvent->id));
        $this->assertNotNull(ActivityEvent::query()->withoutGlobalScopes()->find($recentEvent->id));
        $this->assertSame($seededEvents + 2, ActivityEvent::query()->withoutGlobalScopes()->count());

        $this->assertNull(ExportJob::query()->withoutGlobalScopes()->find($oldExport->id));
        $this->assertNotNull(ExportJob::query()->withoutGlobalScopes()->find($freshExport->id));
        $this->assertNotNull(ExportJob::query()->withoutGlobalScopes()->find($heldExport->id));
        $this->assertNull(IdempotencyKey::query()->find($staleKey->id));
        $this->assertNotNull(IdempotencyKey::query()->find($liveKey->id));

        // One run row per category with eligible / deleted / held / failed.
        $runs = RetentionRun::query()->withoutGlobalScopes()->get()->keyBy('category');
        $this->assertSame(['activity_events', 'exports', 'idempotency_keys', 'screenshots'], $runs->keys()->sort()->values()->all());
        $counts = static fn (RetentionRun $r) => [$r->eligible, $r->deleted, $r->held, $r->failed, $r->status];
        $this->assertSame([1, 1, 2, 0, 'COMPLETED'], $counts($runs['screenshots']));
        $this->assertSame([2, 2, 1, 0, 'COMPLETED'], $counts($runs['activity_events']));
        $this->assertSame([1, 1, 1, 0, 'COMPLETED'], $counts($runs['exports']));
        $this->assertSame([1, 1, 0, 0, 'COMPLETED'], $counts($runs['idempotency_keys']));
        $this->assertSame(4, AuditEvent::query()->withoutGlobalScopes()->where('action', 'retention.run')->where('result', 'SUCCESS')->count());
        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'retention.run')->where('target_id', $runs['screenshots']->id)->first();
        $this->assertSame(['category' => 'screenshots', 'eligible' => 1, 'deleted' => 1, 'held' => 2, 'failed' => 0, 'policyVersion' => 1], $audit->change['after']);

        // The overview now shows the run and nothing left to purge except held items.
        $summary = $this->as('bilal')->getApi('/admin/retention')->assertOk()->json();
        $this->assertNotEmpty($summary['lastRunAt']);
        $this->assertSame(['category' => 'Screenshots', 'period' => '30 days', 'eligible' => 0, 'held' => 2], $this->rule($summary, 'Screenshots'));
        $this->assertSame(1, $this->rule($summary, 'Raw app/domain/idle events')['held']);
        $this->assertCount(4, $summary['lastRuns']);

        // Running again is idempotent: nothing more is eligible.
        $this->artisan('retention:run')->assertExitCode(0);
        $this->assertSame(0, RetentionRun::query()->withoutGlobalScopes()->where('category', 'screenshots')->orderByDesc('created_at')->orderByDesc('id')->first()->deleted + 0);
        $this->assertSame(2, RetentionRun::query()->withoutGlobalScopes()->where('category', 'screenshots')->sum('held') / 2);
    }

    public function test_releasing_a_hold_makes_the_record_eligible_again(): void
    {
        $this->approveRetention();
        $this->fakeStorage();
        $shot = $this->screenshot('ali', 45);
        $hold = RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'TrackingSession', 'target_id' => $shot->session_id, 'reason' => 'Incident review']);

        $this->artisan('retention:run')->assertExitCode(0);
        $this->assertNotNull($shot->fresh()->media_id);

        $this->as('ayesha')->postApi("/admin/retention/holds/{$hold->id}/release", ['reason' => 'Review closed'])->assertOk()->assertJsonPath('active', false);
        $this->artisan('retention:run')->assertExitCode(0);
        $this->assertNull($shot->fresh()->media_id);
    }

    public function test_failed_deletions_are_recorded_alert_admins_and_are_retried(): void
    {
        if (! interface_exists(self::BROKER)) {
            $this->markTestSkipped('No storage layer in this build.');
        }
        $this->approveRetention();
        $ok = $this->screenshot('ali', 40);
        $broken = $this->screenshot('ali', 41);
        $this->fakeStorage([$broken->media_id]);

        $this->artisan('retention:run')->expectsOutputToContain('some deletions failed')->assertExitCode(1);

        $this->assertNull($ok->fresh()->media_id);
        // The failed item keeps its image reference and state so the next run retries it.
        $this->assertSame($broken->media_id, $broken->fresh()->media_id);
        $this->assertSame('AVAILABLE', MediaAsset::query()->withoutGlobalScopes()->find($broken->media_id)->state);

        $run = RetentionRun::query()->withoutGlobalScopes()->where('category', 'screenshots')->first();
        $this->assertSame([2, 1, 0, 1, 'FAILED'], [$run->eligible, $run->deleted, $run->held, $run->failed, $run->status]);
        $this->assertSame('FAILED', AuditEvent::query()->withoutGlobalScopes()->where('action', 'retention.run')->where('target_id', $run->id)->first()->result);

        $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('bilal'))->where('title', 'Retention deletions failed')->first();
        $this->assertNotNull($notice);
        $this->assertTrue((bool) $notice->mandatory);
        $this->assertFalse(Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ali'))->where('title', 'Retention deletions failed')->exists());

        $retention = collect($this->as('bilal')->getApi('/admin/release-checklist')->json('items'))->firstWhere('key', 'retention');
        $this->assertStringContainsString('The last retention run left 1 failed deletion(s).', $retention['detail']);

        // Provider recovered: the retry succeeds.
        $this->fakeStorage();
        $this->artisan('retention:run')->assertExitCode(0);
        $this->assertNull($broken->fresh()->media_id);
    }

    /* ------------------------------------------------------------ holds API */

    public function test_holds_are_placed_listed_and_released_by_admins_with_a_reason(): void
    {
        $shot = $this->screenshot('ali', 2);
        $this->assertApiError($this->as('bilal')->postApi('/admin/retention/holds', ['targetType' => 'Screenshot', 'targetId' => $shot->id]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi('/admin/retention/holds', ['targetType' => 'Invoice', 'reason' => 'Not a thing']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.targetType', 'Choose what to hold.');
        $this->assertApiError($this->postApi('/admin/retention/holds', ['targetType' => 'Screenshot', 'targetId' => $this->id('no-such-shot'), 'reason' => 'Guessing ids']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.targetId', 'Record not found.');
        $this->assertApiError($this->postApi('/admin/retention/holds', ['targetType' => 'Employee', 'reason' => 'Nobody chosen']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.employeeId', 'Choose an employee.');
        $this->assertApiError($this->postApi('/admin/retention/holds', ['targetType' => 'MediaAsset', 'reason' => 'All media']), 400, 'VALIDATION_ERROR');
        $this->assertSame(0, RetentionHold::query()->withoutGlobalScopes()->count());

        $placed = $this->postApi('/admin/retention/holds', ['targetType' => 'Screenshot', 'targetId' => $shot->id, 'reason' => 'Dispute DSP-12'])->assertOk();
        $placed->assertJsonPath('targetType', 'Screenshot')->assertJsonPath('targetId', $shot->id)->assertJsonPath('active', true)
            ->assertJsonPath('reason', 'Dispute DSP-12')->assertJsonPath('placedBy', $this->usr('bilal'))->assertJsonPath('placedByName', 'Bilal Ahmed');
        $employeeHold = $this->as('ayesha')->postApi('/admin/retention/holds', ['targetType' => 'Employee', 'employeeId' => $this->emp('ali'), 'reason' => 'Legal hold LH-3'])->assertOk();
        $employeeHold->assertJsonPath('employeeName', 'Ali Hassan')->assertJsonMissingPath('targetId');

        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'retention.hold.place')->where('target_id', $placed->json('id'))->first();
        $this->assertSame('Dispute DSP-12', $audit->reason);

        $this->assertCount(2, $this->getApi('/admin/retention/holds')->assertOk()->json('items'));
        $this->getApi('/admin/retention')->assertJsonPath('activeHolds', 2);

        $id = $placed->json('id');
        $this->assertApiError($this->postApi("/admin/retention/holds/$id/release"), 400, 'VALIDATION_ERROR');
        $released = $this->postApi("/admin/retention/holds/$id/release", ['reason' => 'Dispute closed'])->assertOk();
        $released->assertJsonPath('active', false);
        $this->assertNotNull($released->json('releasedAt'));
        $this->assertApiError($this->postApi("/admin/retention/holds/$id/release", ['reason' => 'Again']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/admin/retention/holds/'.$this->id('nope').'/release', ['reason' => 'Missing']), 404, 'NOT_FOUND');
        $this->assertTrue(AuditEvent::query()->withoutGlobalScopes()->where('action', 'retention.hold.release')->where('target_id', $id)->where('reason', 'Dispute closed')->exists());

        $this->assertCount(1, $this->getApi('/admin/retention/holds?active=true')->json('items'));
        $this->assertCount(2, $this->getApi('/admin/retention/holds')->json('items'));
    }

    public function test_holds_are_restricted_to_owner_and_admin(): void
    {
        $hold = RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'Employee', 'employee_id' => $this->emp('ali'), 'reason' => 'Legal hold']);
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/retention/holds'), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi('/admin/retention/holds', ['targetType' => 'Employee', 'employeeId' => $this->emp('ali'), 'reason' => 'Mine']), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi("/admin/retention/holds/{$hold->id}/release", ['reason' => 'Let it go']), 403, 'FORBIDDEN');
        }
        $this->assertNull($hold->fresh()->released_at);
        $this->assertSame(1, RetentionHold::query()->withoutGlobalScopes()->count());
    }

    /* ------------------------------------------------------------ exports:prune */

    public function test_exports_prune_removes_only_expired_export_jobs(): void
    {
        $expired = $this->export(30);
        $fresh = $this->export(1);
        $held = $this->export(72);
        RetentionHold::query()->create(['organization_id' => Demo::org(), 'target_type' => 'ExportJob', 'target_id' => $held->id, 'reason' => 'Audit request']);

        $this->artisan('exports:prune --dry-run')->expectsOutputToContain('Would prune 1 expired export job(s); 1 kept under hold.')->assertExitCode(0);
        $this->assertNotNull(ExportJob::query()->withoutGlobalScopes()->find($expired->id));

        // Pruning does not depend on the retention policy being approved: exports simply expire.
        $this->artisan('exports:prune')->expectsOutputToContain('Pruned 1 expired export job(s); 1 kept under hold.')->assertExitCode(0);
        $this->assertNull(ExportJob::query()->withoutGlobalScopes()->find($expired->id));
        $this->assertNotNull(ExportJob::query()->withoutGlobalScopes()->find($fresh->id));
        $this->assertNotNull(ExportJob::query()->withoutGlobalScopes()->find($held->id));
    }

    public function test_jobs_are_scheduled(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $retention = $events->first(fn ($e) => str_contains($e->command ?? '', 'retention:run'));
        $prune = $events->first(fn ($e) => str_contains($e->command ?? '', 'exports:prune'));
        $this->assertNotNull($retention);
        $this->assertNotNull($prune);
        $this->assertSame('30 2 * * *', $retention->expression);
        $this->assertSame('0 * * * *', $prune->expression);
    }
}
