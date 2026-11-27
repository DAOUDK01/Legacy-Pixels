<?php

namespace Tests\Feature\Admin;

use App\Models\AuditEvent;
use App\Models\Notification;
use App\Models\Organization;
use Database\Seeders\Demo;
use Tests\TestCase;

/** Organization settings and operator switches (specification sections 12, 15, 29). */
class OrganizationAndOperationsTest extends TestCase
{
    private function org(): Organization
    {
        return Organization::query()->findOrFail(Demo::org());
    }

    public function test_settings_are_readable_by_admins_and_policy_readers_without_internal_settings(): void
    {
        $admin = $this->as('bilal')->getApi('/admin/organization')->assertOk();
        $admin->assertExactJson([
            'id' => Demo::org(), 'name' => 'Legacy Pixels', 'timezone' => 'Asia/Karachi', 'payrollCurrency' => 'PKR',
            'status' => 'ACTIVE', 'activePolicyVersion' => 3, 'canEdit' => true,
        ]);
        // Operational switches, keys and tokens are never part of a settings response.
        $this->assertStringNotContainsStringIgnoringCase('settings', $admin->getContent());
        $this->assertStringNotContainsStringIgnoringCase('credential', $admin->getContent());

        $this->as('ayesha')->getApi('/admin/organization')->assertOk()->assertJsonPath('canEdit', true);
        $this->as('sana')->getApi('/admin/organization')->assertOk()->assertJsonPath('canEdit', false);
        foreach (['ali', 'hamza', 'omar', 'zara', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/organization'), 403, 'FORBIDDEN');
        }
    }

    public function test_admin_updates_name_and_timezone_and_the_change_is_audited_with_before_and_after(): void
    {
        $response = $this->as('bilal')->patchApi('/admin/organization', ['name' => '  Legacy Pixels Studio ', 'timezone' => 'Europe/London', 'payrollCurrency' => 'PKR'])->assertOk();
        $response->assertJsonPath('name', 'Legacy Pixels Studio')->assertJsonPath('timezone', 'Europe/London')->assertJsonPath('payrollCurrency', 'PKR')
            ->assertJsonMissingPath('canEdit');

        $this->assertSame('Europe/London', $this->org()->timezone);
        $this->getApi('/me')->assertJsonPath('organization.timezone', 'Europe/London');

        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'organization.update')->latest('occurred_at')->first();
        $this->assertSame(['name' => 'Legacy Pixels', 'timezone' => 'Asia/Karachi'], $audit->change['before']);
        $this->assertSame(['name' => 'Legacy Pixels Studio', 'timezone' => 'Europe/London'], $audit->change['after']);
        $this->assertSame($this->usr('bilal'), $audit->actor_id);
    }

    public function test_update_validates_name_timezone_and_currency(): void
    {
        $bad = $this->as('ayesha')->patchApi('/admin/organization', ['name' => '  ', 'timezone' => 'Mars/Olympus_Mons', 'payrollCurrency' => 'XYZ']);
        $this->assertApiError($bad, 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.name', 'Name is required.')
            ->assertJsonPath('fieldErrors.timezone', 'Enter a valid IANA timezone, e.g. Asia/Karachi.')
            ->assertJsonPath('fieldErrors.payrollCurrency', 'Use an ISO 4217 code like PKR.');
        $this->assertApiError($this->patchApi('/admin/organization', ['payrollCurrency' => 'pkr']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi('/admin/organization', ['timezone' => '']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi('/admin/organization', ['status' => 'SUSPENDED']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.status', 'Unknown property.');
        $this->assertApiError($this->patchApi('/admin/organization', ['settings' => ['agentKillSwitch' => true]]), 400, 'VALIDATION_ERROR');

        $org = $this->org();
        $this->assertSame(['Legacy Pixels', 'Asia/Karachi', 'PKR'], [$org->name, $org->timezone, $org->payroll_currency]);
    }

    public function test_currency_cannot_change_while_a_payroll_run_is_open(): void
    {
        $blocked = $this->as('ayesha')->patchApi('/admin/organization', ['payrollCurrency' => 'USD']);
        $this->assertApiError($blocked, 422, 'POLICY_BLOCKED');
        $this->assertSame('PKR', $this->org()->payroll_currency);

        \App\Models\PayrollRun::query()->withoutGlobalScopes()->whereKey($this->id('run-1'))->update(['state' => 'PAID']);
        $this->patchApi('/admin/organization', ['payrollCurrency' => 'USD'])->assertOk()->assertJsonPath('payrollCurrency', 'USD');
    }

    public function test_only_holders_of_admin_settings_can_update(): void
    {
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->patchApi('/admin/organization', ['name' => 'Hacked']), 403, 'FORBIDDEN');
        }
        $this->assertSame('Legacy Pixels', $this->org()->name);
    }

    public function test_operations_switches_are_visible_to_admins_only(): void
    {
        $this->as('bilal')->getApi('/admin/operations')->assertOk()->assertExactJson(['agentKillSwitch' => false, 'driveUnavailable' => false]);
        $this->as('ayesha')->getApi('/admin/operations')->assertOk();
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/admin/operations'), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi('/admin/operations', ['agentKillSwitch' => true, 'reason' => 'because']), 403, 'FORBIDDEN');
        }
        $this->assertFalse((bool) $this->org()->setting('agentKillSwitch'));
    }

    public function test_kill_switch_requires_a_reason_is_audited_and_alerts_admins_and_owners(): void
    {
        $this->assertApiError($this->as('bilal')->postApi('/admin/operations', ['agentKillSwitch' => true]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi('/admin/operations', ['reason' => 'Nothing selected']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/admin/operations', ['agentKillSwitch' => 'maybe', 'reason' => 'Bad value']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/admin/operations', ['latencyMs' => 5, 'reason' => 'Unknown key']), 400, 'VALIDATION_ERROR');
        $this->assertFalse((bool) $this->org()->setting('agentKillSwitch'));

        $response = $this->postApi('/admin/operations', ['agentKillSwitch' => true, 'reason' => 'Collection privacy defect INC-7'])->assertOk();
        $response->assertJsonPath('agentKillSwitch', true)->assertJsonPath('driveUnavailable', false)
            ->assertJsonPath('lastChange.reason', 'Collection privacy defect INC-7')->assertJsonPath('lastChange.by', 'Bilal Ahmed')
            ->assertJsonPath('lastChange.changes.agentKillSwitch', true);
        // The monitoring domain reads the switch from the organization settings.
        $this->assertTrue($this->org()->setting('agentKillSwitch'));
        $this->assertFalse((bool) $this->org()->setting('driveUnavailable'));

        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'operations.update')->latest('occurred_at')->first();
        $this->assertSame('Collection privacy defect INC-7', $audit->reason);
        $this->assertSame(['agentKillSwitch' => false], $audit->change['before']);
        $this->assertSame(['agentKillSwitch' => true], $audit->change['after']);

        foreach (['bilal', 'ayesha'] as $persona) {
            $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr($persona))->where('title', 'Agent kill switch turned on')->first();
            $this->assertNotNull($notice, "$persona was not notified");
            $this->assertSame('SECURITY', $notice->kind);
            $this->assertTrue((bool) $notice->mandatory);
            $this->assertStringContainsString('INC-7', $notice->body);
        }
        $this->assertFalse(Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ali'))->where('title', 'Agent kill switch turned on')->exists());

        // Repeating the same value changes nothing and is not logged again.
        $count = AuditEvent::query()->withoutGlobalScopes()->where('action', 'operations.update')->count();
        $this->postApi('/admin/operations', ['agentKillSwitch' => true, 'reason' => 'Still on'])->assertOk()->assertJsonPath('agentKillSwitch', true);
        $this->assertSame($count, AuditEvent::query()->withoutGlobalScopes()->where('action', 'operations.update')->count());

        $this->as('ayesha')->postApi('/admin/operations', ['agentKillSwitch' => false, 'reason' => 'Fix deployed'])->assertOk()->assertJsonPath('agentKillSwitch', false);
        $this->assertFalse($this->org()->setting('agentKillSwitch'));
    }

    public function test_drive_pause_is_reflected_in_media_health_and_the_release_checklist(): void
    {
        $this->as('bilal')->getApi('/admin/media-health')->assertOk()->assertJsonPath('driveUnavailable', false);
        $this->postApi('/admin/operations', ['driveUnavailable' => true, 'agentKillSwitch' => false, 'reason' => 'Drive quota alert'])->assertOk()
            ->assertJsonPath('driveUnavailable', true)->assertJsonPath('agentKillSwitch', false);

        $this->assertTrue($this->org()->setting('driveUnavailable'));
        $this->getApi('/admin/media-health')->assertOk()->assertJsonPath('driveUnavailable', true);
        $storage = collect($this->getApi('/admin/release-checklist')->assertOk()->json('items'))->firstWhere('key', 'storage');
        $this->assertSame('FAIL', $storage['status']);
        $this->assertStringContainsString('Drive is currently unavailable.', $storage['detail']);
        $this->assertTrue(Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->where('title', 'Media finalization paused')->exists());
    }
}
