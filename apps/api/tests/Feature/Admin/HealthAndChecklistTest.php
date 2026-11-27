<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\MediaHealth;
use App\Models\BackupManifest;
use App\Models\Device;
use App\Models\MediaAsset;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\PayrollRun;
use App\Models\PolicyAcknowledgement;
use App\Models\PolicyVersion;
use App\Models\RoleAssignment;
use App\Models\User;
use Database\Seeders\Demo;
use Tests\TestCase;

/** Media health, agent fleet and release checklist derived from real state (sections 15, 19, 29, 30). */
class HealthAndChecklistTest extends TestCase
{
    private function media(string $category, string $state, int $size, ?int $actual = null): MediaAsset
    {
        return MediaAsset::query()->create([
            'organization_id' => Demo::org(), 'category' => $category, 'name' => 'health-test.bin', 'mime_type' => 'application/octet-stream',
            'size_bytes' => $size, 'actual_size' => $actual, 'state' => $state,
        ]);
    }

    private function checklist(string $as = 'ayesha'): array
    {
        return collect($this->as($as)->getApi('/admin/release-checklist')->assertOk()->json('items'))->keyBy('key')->all();
    }

    private function approveAllPolicies(): void
    {
        PolicyVersion::query()->withoutGlobalScopes()->where('type', 'MONITORING')->where('status', 'PENDING_APPROVAL')->delete();
        PolicyVersion::query()->withoutGlobalScopes()->whereIn('status', ['DRAFT', 'PENDING_APPROVAL'])->update(['status' => 'APPROVED']);
    }

    /* ------------------------------------------------------------ media health */

    public function test_media_health_reports_usage_from_media_rows(): void
    {
        $base = $this->as('bilal')->getApi('/admin/media-health')->assertOk();
        $base->assertJsonStructure(['poolBytes', 'usedBytes', 'usedPct', 'thresholds', 'level', 'byCategory' => [['category', 'bytes']],
            'pendingTransfers', 'failedScans', 'quarantined', 'outboxBacklog', 'driveUnavailable', 'screenshotForecastBytesPerMonth']);
        $base->assertJsonPath('poolBytes', 2 * 1024 ** 4)->assertJsonPath('thresholds', [70, 85, 95])->assertJsonPath('level', 'OK')
            ->assertJsonPath('failedScans', 1)->assertJsonPath('quarantined', 1)->assertJsonPath('driveUnavailable', false)
            ->assertJsonPath('screenshotForecastBytesPerMonth', 10560000000)
            ->assertJsonMissingPath('lastBackupAt'); // no backup has been recorded yet
        $before = $base->json();
        $hr = collect($before['byCategory'])->firstWhere('category', 'HR_DOCUMENT')['bytes'] ?? 0;
        $this->assertSame(array_sum(array_column($before['byCategory'], 'bytes')), $before['usedBytes']);

        $GB = 1024 ** 3;
        $this->media('HR_DOCUMENT', 'AVAILABLE', 5 * $GB, 4 * $GB);   // actual size wins over the declared size
        $this->media('HR_DOCUMENT', 'RECEIVING', 2 * $GB);            // pending: declared size counts
        $this->media('PROJECT_OUTPUT', 'SCANNING', $GB);
        $this->media('PROJECT_OUTPUT', 'TRANSFERRING', $GB);
        $this->media('PROJECT_OUTPUT', 'FAILED', $GB);
        $this->media('PROJECT_OUTPUT', 'QUARANTINED', $GB);
        $this->media('SCREENSHOT', 'DELETED', 50 * $GB, 50 * $GB);    // tombstones occupy nothing
        $this->media('PROJECT_OUTPUT', 'EXPIRED', 50 * $GB);          // expired uploads never reached the pool
        BackupManifest::query()->create(['organization_id' => Demo::org(), 'kind' => 'database', 'taken_at' => now()->subHours(30), 'location' => 'backup://db/1']);
        $latest = BackupManifest::query()->create(['kind' => 'media', 'taken_at' => now()->subHours(3)->startOfSecond(), 'location' => 'backup://media/1']);
        OutboxEvent::query()->create(['organization_id' => Demo::org(), 'type' => 'no.such.handler', 'payload' => [], 'status' => 'PENDING', 'attempts' => 1, 'available_at' => now()->addHour()]);

        $after = $this->getApi('/admin/media-health')->assertOk()->json();
        $this->assertSame($before['usedBytes'] + 10 * $GB, $after['usedBytes']);
        $this->assertSame($hr + 6 * $GB, collect($after['byCategory'])->firstWhere('category', 'HR_DOCUMENT')['bytes']);
        $this->assertSame($before['pendingTransfers'] + 3, $after['pendingTransfers']);
        $this->assertSame($before['failedScans'] + 1, $after['failedScans']);
        $this->assertSame($before['quarantined'] + 1, $after['quarantined']);
        $this->assertSame($before['outboxBacklog'] + 1, $after['outboxBacklog']);
        $this->assertSame(round($after['usedBytes'] / $after['poolBytes'] * 1000) / 10, (float) $after['usedPct']);
        $this->assertSame($latest->taken_at->format('Y-m-d\TH:i:s.v\Z'), $after['lastBackupAt']);
        // Largest category first.
        $bytes = array_column($after['byCategory'], 'bytes');
        $sorted = $bytes;
        rsort($sorted);
        $this->assertSame($sorted, $bytes);
        // No provider identifiers or credentials in the health payload.
        $this->assertStringNotContainsStringIgnoringCase('drive_id', json_encode($after));
        $this->assertStringNotContainsStringIgnoringCase('fileId', json_encode($after));
    }

    public function test_capacity_alert_levels_at_70_85_and_95_percent(): void
    {
        $this->assertSame('OK', MediaHealth::level(69.9));
        $this->assertSame('WARN_70', MediaHealth::level(70.0));
        $this->assertSame('HIGH_85', MediaHealth::level(85.0));
        $this->assertSame('HIGH_85', MediaHealth::level(94.9));
        $this->assertSame('CRITICAL_95', MediaHealth::level(95.0));

        $used = $this->as('bilal')->getApi('/admin/media-health')->json('usedBytes');
        foreach ([[0.72, 'WARN_70'], [0.87, 'HIGH_85'], [0.97, 'CRITICAL_95'], [0.10, 'OK']] as [$fraction, $level]) {
            config(['portal.storage.pool_bytes' => (int) ceil($used / $fraction)]);
            $health = $this->getApi('/admin/media-health')->assertOk();
            $health->assertJsonPath('level', $level);
            $this->assertEqualsWithDelta($fraction * 100, $health->json('usedPct'), 0.11);
        }
    }

    public function test_other_workspace_usage_is_included_when_the_operator_recorded_it(): void
    {
        $org = Organization::query()->findOrFail(Demo::org());
        $org->putSetting('otherWorkspaceBytes', 200 * 1024 ** 3);
        $health = $this->as('ayesha')->getApi('/admin/media-health')->assertOk()->json();
        $this->assertSame(200 * 1024 ** 3, collect($health['byCategory'])->firstWhere('category', 'OTHER_WORKSPACE')['bytes']);
        $this->assertSame(array_sum(array_column($health['byCategory'], 'bytes')), $health['usedBytes']);
    }

    public function test_media_health_is_limited_to_administrators(): void
    {
        $this->as('ayesha')->getApi('/admin/media-health')->assertOk();
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/media-health'), 403, 'FORBIDDEN');
        }
    }

    /* ------------------------------------------------------------ agent versions */

    public function test_agent_versions_and_device_inventory_come_from_devices(): void
    {
        $response = $this->as('bilal')->getApi('/admin/agent-versions')->assertOk();
        $response->assertJsonPath('latestVersion', '1.0.3')
            ->assertJsonPath('versions', [
                ['version' => '1.0.3', 'active' => 2, 'pending' => 1, 'revoked' => 0],
                ['version' => '1.0.2', 'active' => 1, 'pending' => 0, 'revoked' => 1],
            ]);
        $devices = collect($response->json('devices'))->keyBy('hostname');
        $this->assertCount(5, $devices);
        $this->assertSame(['id', 'employeeId', 'employeeName', 'hostname', 'agentVersion', 'status', 'lastSeen'], array_keys($devices['LP-WS-07']));
        $this->assertSame('Ali Hassan', $devices['LP-WS-07']['employeeName']);
        $this->assertSame('REVOKED', $devices['LP-WS-11']['status']);
        $this->assertArrayNotHasKey('lastSeen', $devices['LP-MO-01']); // never seen: omitted, not null
        // Credential material is never part of the inventory.
        $this->assertStringNotContainsStringIgnoringCase('credential', $response->getContent());
        $this->assertStringNotContainsStringIgnoringCase('publicKey', $response->getContent());

        // A newer configured release appears first even before any device runs it.
        config(['portal.agent.latest_version' => '1.1.0']);
        Device::query()->withoutGlobalScopes()->whereKey($this->id('dev-usman'))->update(['agent_version' => '1.0.10']);
        $versions = $this->getApi('/admin/agent-versions')->assertOk()->json('versions');
        $this->assertSame(['1.1.0', '1.0.10', '1.0.3', '1.0.2'], array_column($versions, 'version'));
        $this->assertSame(['version' => '1.1.0', 'active' => 0, 'pending' => 0, 'revoked' => 0], $versions[0]);

        $this->as('ayesha')->getApi('/admin/agent-versions')->assertOk();
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/agent-versions'), 403, 'FORBIDDEN');
        }
    }

    /* ------------------------------------------------------------ release checklist */

    public function test_release_checklist_has_the_ten_section_30_items_derived_from_state(): void
    {
        $items = $this->checklist('bilal');
        $this->assertSame(['scope', 'decisions', 'storage', 'rbac', 'agent', 'scoring', 'payroll', 'retention', 'gates', 'training'], array_keys($items));
        foreach ($items as $item) {
            $this->assertSame(['key', 'label', 'status', 'detail'], array_keys($item));
            $this->assertContains($item['status'], ['PASS', 'FAIL', 'MANUAL']);
            $this->assertNotSame('', $item['detail']);
        }
        $this->assertSame('MANUAL', $items['scope']['status']);
        $this->assertSame('MANUAL', $items['training']['status']);

        $this->assertSame('FAIL', $items['decisions']['status']);
        $this->assertStringContainsString('2 policy version(s) not approved', $items['decisions']['detail']);
        $this->assertStringContainsString('No approved policy for: RETENTION.', $items['decisions']['detail']);
        $this->assertSame('FAIL', $items['storage']['status']); // local driver in this environment
        $this->assertSame('MANUAL', $items['rbac']['status']);
        $this->assertSame('MANUAL', $items['agent']['status']);
        $this->assertSame('PASS', $items['scoring']['status']);
        $this->assertSame('FAIL', $items['payroll']['status']);
        $this->assertStringContainsString('1 paid run(s) on record; at least two shadow cycles required.', $items['payroll']['detail']);
        $this->assertStringContainsString('open payroll exception(s)', $items['payroll']['detail']);
        $this->assertSame('FAIL', $items['retention']['status']);
        $this->assertStringContainsString('Retention policy is not approved', $items['retention']['detail']);
        $this->assertSame('FAIL', $items['gates']['status']); // development sign-in is on while testing
        $this->assertStringContainsString('Development sign-in is enabled', $items['gates']['detail']);

        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/release-checklist'), 403, 'FORBIDDEN');
        }
    }

    public function test_decisions_pass_once_every_policy_type_is_approved(): void
    {
        $this->approveAllPolicies();
        $items = $this->checklist();
        $this->assertSame('PASS', $items['decisions']['status']);
        $this->assertSame('All policy versions approved.', $items['decisions']['detail']);

        PolicyVersion::query()->withoutGlobalScopes()->where('type', 'COMPENSATION')->update(['status' => 'SUPERSEDED']);
        $items = $this->checklist();
        $this->assertSame('FAIL', $items['decisions']['status']);
        $this->assertStringContainsString('COMPENSATION', $items['decisions']['detail']);
        $this->assertStringContainsString('Compensation policy not approved.', $items['payroll']['detail']);
    }

    public function test_storage_item_follows_the_configured_driver(): void
    {
        config(['portal.storage.driver' => 'drive', 'portal.storage.drive.project_drive_id' => 'drv-project', 'portal.storage.drive.sensitive_drive_id' => 'drv-sensitive',
            'portal.storage.drive.hr_drive_id' => null, 'portal.storage.drive.credentials' => '/run/secrets/google.json']);
        $storage = $this->checklist()['storage'];
        $this->assertSame('FAIL', $storage['status']);
        $this->assertStringContainsString('HR documents', $storage['detail']);
        // Configuration values themselves are never echoed.
        $this->assertStringNotContainsString('drv-project', json_encode($this->checklist()));
        $this->assertStringNotContainsString('google.json', json_encode($this->checklist()));

        config(['portal.storage.drive.hr_drive_id' => 'drv-hr']);
        $this->assertSame('MANUAL', $this->checklist()['storage']['status']);

        config(['portal.storage.pool_bytes' => 1024]);
        $storage = $this->checklist()['storage'];
        $this->assertSame('FAIL', $storage['status']);
        $this->assertStringContainsString('approved usable pool', $storage['detail']);
    }

    public function test_agent_item_requires_an_approved_and_acknowledged_monitoring_policy(): void
    {
        // Approving v4 changes the collection scope: enrolled employees have not acknowledged it yet.
        $this->as('ayesha')->postApi('/policies/'.$this->id('pol-mon-4').'/approve', ['reason' => 'Privacy review complete'])->assertOk();
        $agent = $this->checklist()['agent'];
        $this->assertSame('FAIL', $agent['status']);
        $this->assertSame('3 enrolled employee(s) have not acknowledged monitoring policy v4.', $agent['detail']);

        foreach (['ali', 'fatima', 'usman'] as $persona) {
            PolicyAcknowledgement::query()->create(['organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'policy_type' => 'MONITORING', 'version' => 4, 'acknowledged_at' => now()]);
        }
        $agent = $this->checklist()['agent'];
        $this->assertSame('MANUAL', $agent['status']);
        $this->assertStringContainsString('1 active device(s) are not on agent 1.0.3', $agent['detail']);

        PolicyVersion::query()->withoutGlobalScopes()->where('type', 'MONITORING')->update(['status' => 'SUPERSEDED']);
        $this->assertSame('Monitoring policy not approved.', $this->checklist()['agent']['detail']);
    }

    public function test_rbac_item_fails_for_privileged_accounts_without_mfa_or_open_ended_auditors(): void
    {
        User::query()->withoutGlobalScopes()->whereKey($this->usr('omar'))->update(['mfa_enrolled' => false]);
        $rbac = $this->checklist()['rbac'];
        $this->assertSame('FAIL', $rbac['status']);
        $this->assertStringContainsString('1 privileged account(s) have not enrolled MFA', $rbac['detail']);

        User::query()->withoutGlobalScopes()->whereKey($this->usr('omar'))->update(['mfa_enrolled' => true]);
        RoleAssignment::query()->withoutGlobalScopes()->whereKey($this->id('ra-nadia-auditor'))->update(['valid_to' => null]);
        $rbac = $this->checklist()['rbac'];
        $this->assertSame('FAIL', $rbac['status']);
        $this->assertStringContainsString('1 auditor grant(s) have no end date.', $rbac['detail']);
    }

    public function test_payroll_item_passes_after_two_paid_cycles_without_open_exceptions(): void
    {
        PayrollRun::query()->withoutGlobalScopes()->whereKey($this->id('run-1'))->update(['state' => 'PAID']);
        $payroll = $this->checklist()['payroll'];
        $this->assertSame('PASS', $payroll['status']);
        $this->assertStringContainsString('2 paid run(s) on record', $payroll['detail']);
    }

    public function test_retention_item_needs_an_approved_policy_and_recent_backups(): void
    {
        $this->approveAllPolicies();
        $retention = $this->checklist()['retention'];
        $this->assertSame('FAIL', $retention['status']);
        $this->assertStringContainsString('No database backup is recorded.', $retention['detail']);
        $this->assertStringContainsString('No media backup is recorded.', $retention['detail']);

        BackupManifest::query()->create(['organization_id' => Demo::org(), 'kind' => 'database', 'taken_at' => now()->subHours(2), 'location' => 'backup://db/2']);
        BackupManifest::query()->create(['organization_id' => Demo::org(), 'kind' => 'media', 'taken_at' => now()->subDays(4), 'location' => 'backup://media/2']);
        $retention = $this->checklist()['retention'];
        $this->assertSame('FAIL', $retention['status']);
        $this->assertSame('Latest media backup is older than 36 hours.', $retention['detail']);

        BackupManifest::query()->create(['organization_id' => Demo::org(), 'kind' => 'media', 'taken_at' => now()->subHours(20), 'location' => 'backup://media/3']);
        $this->assertSame('MANUAL', $this->checklist()['retention']['status']);
    }

    public function test_security_gates_react_to_identity_configuration_and_dead_outbox_events(): void
    {
        config(['portal.dev_login' => false, 'portal.oidc.client_id' => 'client', 'portal.oidc.client_secret' => 'shh-secret', 'portal.oidc.redirect_uri' => 'https://portal.test/cb',
            'portal.session.secure' => true, 'app.debug' => false]);
        $gates = $this->checklist()['gates'];
        $this->assertSame('MANUAL', $gates['status']);
        $this->assertStringNotContainsString('shh-secret', json_encode($this->checklist()));

        OutboxEvent::query()->create(['organization_id' => Demo::org(), 'type' => 'notify', 'payload' => [], 'status' => 'DEAD', 'attempts' => 10, 'available_at' => now()]);
        $gates = $this->checklist()['gates'];
        $this->assertSame('FAIL', $gates['status']);
        $this->assertSame('1 dead-lettered outbox event(s) need attention.', $gates['detail']);

        config(['portal.oidc.client_id' => null]);
        $this->assertStringContainsString('The OIDC identity provider is not configured.', $this->checklist()['gates']['detail']);
    }
}
