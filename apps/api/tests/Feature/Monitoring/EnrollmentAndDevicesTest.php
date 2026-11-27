<?php

namespace Tests\Feature\Monitoring;

use App\Http\Middleware\AuthenticateDevice;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EnrollmentCode;
use App\Models\Notification;
use App\Models\TrackingSession;
use Tests\TestCase;

/** Device enrollment and revocation (specification sections 3, 10; AC06). */
class EnrollmentAndDevicesTest extends TestCase
{
    use AgentHelpers;

    private const ENROLL = ['publicKey' => 'pk', 'acknowledgedPolicyVersion' => 3];

    public function test_enrollment_codes_are_single_use(): void
    {
        $device = $this->enroll();
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'TEST-CODE'] + self::ENROLL), 401, 'AUTH_REQUIRED');

        $row = Device::query()->findOrFail($device['deviceId']);
        $this->assertSame(['ACTIVE', 'TEST-PC', $this->emp('ali'), 3], [$row->status, $row->hostname, $row->employee_id, $row->policy_version]);
        $this->assertSame(AuthenticateDevice::hash($device['deviceCredential']), $row->credential_hash); // only the hash is stored
        $this->assertArrayNotHasKey('credentialHash', $row->toApi());
        $this->assertTrue(AuditEvent::query()->where('action', 'agent.enroll')->where('target_id', $row->id)->exists());
    }

    public function test_employee_requests_a_short_lived_code_that_is_stored_hashed(): void
    {
        $this->freeze();
        $issued = $this->as('ali')->postApi('/agent/enroll-code')->assertOk();
        $code = $issued->json('code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        $this->assertEquals(now()->addMinutes(10), \Illuminate\Support\Carbon::parse($issued->json('expiresAt')));

        $entry = EnrollmentCode::query()->where('employee_id', $this->emp('ali'))->whereNull('used_at')->sole();
        $this->assertSame(hash('sha256', $code), $entry->code_hash);
        $this->assertStringNotContainsString($code, json_encode($entry->getAttributes()));
        $this->getApi('/tracking/me')->assertOk()->assertJsonPath('enrollmentCode.code', $code);
        $this->as('fatima')->getApi('/tracking/me')->assertOk()->assertJsonMissingPath('enrollmentCode'); // shown to its owner only
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'WRONG-ONE'] + self::ENROLL), 401, 'AUTH_REQUIRED');

        // A new code supersedes the old one.
        $second = $this->as('ali')->postApi('/agent/enroll-code')->assertOk()->json('code');
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => $code] + self::ENROLL), 401, 'AUTH_REQUIRED');
        // Typed in lower case without the dash still matches; the credential is returned once.
        $this->postApi('/agent/enroll', ['code' => strtolower(str_replace('-', '', $second))] + self::ENROLL)->assertOk()->assertJsonStructure(['deviceId', 'deviceCredential', 'policyVersion']);
        $this->as('ali')->getApi('/tracking/me')->assertJsonMissingPath('enrollmentCode');
    }

    public function test_expired_codes_wrong_policy_and_missing_key_fail(): void
    {
        $this->freeze();
        $this->enrollmentCode('ali', 'AAAA-BBBB');
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'AAAA-BBBB', 'acknowledgedPolicyVersion' => 3]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'AAAA-BBBB', 'publicKey' => 'pk', 'acknowledgedPolicyVersion' => 2]), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'AAAA-BBBB', 'role' => 'OWNER'] + self::ENROLL), 400, 'VALIDATION_ERROR');

        $this->travel(11)->minutes();
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'AAAA-BBBB'] + self::ENROLL), 401, 'AUTH_REQUIRED');
        $this->assertNull(EnrollmentCode::query()->where('code_hash', EnrollmentCode::hashFor('AAAA-BBBB'))->value('used_at'));
    }

    public function test_inactive_employees_cannot_enroll(): void
    {
        $this->enrollmentCode('hira', 'HIRA-CODE');
        Employee::query()->whereKey($this->emp('hira'))->update(['employment_status' => 'SUSPENDED']);
        $this->assertApiError($this->postApi('/agent/enroll', ['code' => 'HIRA-CODE'] + self::ENROLL), 403, 'FORBIDDEN');
        $this->as('hira')->postApi('/agent/enroll-code')->assertStatus(401); // the portal session itself is refused
        $this->assertApiError($this->as('nadia')->postApi('/agent/enroll-code'), 403, 'FORBIDDEN'); // no employee record
    }

    public function test_device_list_is_scoped(): void
    {
        $all = $this->as('bilal')->getApi('/devices')->assertOk();
        $this->assertContains('LP-WS-07', collect($all->json())->pluck('hostname'));
        $this->assertSame('Ali Hassan', collect($all->json())->firstWhere('hostname', 'LP-WS-07')['employeeName']);
        $this->assertArrayNotHasKey('credentialHash', $all->json(0));
        $this->assertArrayNotHasKey('publicKey', $all->json(0));

        $own = $this->as('ali')->getApi('/devices')->assertOk();
        $this->assertSame([$this->emp('ali')], collect($own->json())->pluck('employeeId')->unique()->values()->all());
        $this->as('nadia')->getApi('/devices')->assertOk()->assertExactJson([]);
    }

    public function test_revoking_a_device_stops_its_sessions_is_audited_and_notifies_admins(): void
    {
        [$cred, $session, $deviceId] = $this->running(2);

        $this->assertApiError($this->as('ali')->postApi("/devices/$deviceId/revoke", ['reason' => 'mine']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/devices/$deviceId/revoke", ['reason' => 'team']), 403, 'FORBIDDEN');
        $this->as('bilal');
        $this->assertApiError($this->postApi("/devices/$deviceId/revoke", ['reason' => ' ']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/devices/'.$this->id('nope').'/revoke', ['reason' => 'Lost laptop']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/devices/not-a-uuid/revoke', ['reason' => 'Lost laptop']), 404, 'NOT_FOUND');

        $this->postApi("/devices/$deviceId/revoke", ['reason' => 'Lost laptop'])->assertOk()->assertJsonPath('status', 'REVOKED')->assertJsonStructure(['revokedAt']);
        $this->assertApiError($this->postApi("/devices/$deviceId/revoke", ['reason' => 'Lost laptop']), 409, 'INVALID_TRANSITION');

        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(['STOPPED', 'DEVICE_REVOKED'], [$row->state, $row->stop_reason]);
        $this->assertTrue(AuditEvent::query()->where('action', 'device.revoke')->where('target_id', $deviceId)->where('reason', 'Lost laptop')->where('actor_id', $this->usr('bilal'))->exists());
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('bilal'))->where('kind', 'SECURITY')->where('title', 'Device revoked')->where('body', 'like', '%TEST-PC%')->exists());

        // AC06: the revoked device can neither start a session nor upload or read configuration.
        $this->assertApiError($this->postApi('/agent/sessions', ['deviceCredential' => $cred]), 401, 'AUTH_REQUIRED');
        $this->assertApiError($this->batch($cred, $session, [$this->ev(1)]), 401, 'AUTH_REQUIRED');
        $this->assertApiError($this->getApi('/agent/config', ['Authorization' => "Bearer $cred"]), 401, 'AUTH_REQUIRED');
    }

    public function test_an_inactive_employees_device_is_denied(): void
    {
        [$cred] = $this->running(1, 'fatima');
        Employee::query()->whereKey($this->emp('fatima'))->update(['employment_status' => 'OFFBOARDED']);
        $this->assertApiError($this->postApi('/agent/sessions', ['deviceCredential' => $cred]), 401, 'AUTH_REQUIRED');
    }
}
