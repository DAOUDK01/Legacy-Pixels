<?php

namespace Tests\Feature\Monitoring;

use App\Http\Middleware\AuthenticateDevice;
use App\Models\AttendanceEvent;
use App\Models\Device;
use App\Models\EnrollmentCode;
use App\Models\Organization;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use Database\Seeders\Demo;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/** Fixtures for driving the agent API through real HTTP requests. */
trait AgentHelpers
{
    /** Session start of the last session opened with openSession(); ev() places events after it. */
    protected Carbon $t0;

    protected function freeze(): Carbon
    {
        $this->travelTo(now()->startOfSecond());

        return now();
    }

    protected function attendance(string $persona, string $kind = 'CHECK_IN'): void
    {
        $this->travel(1)->seconds(); // strictly after any earlier attendance event
        AttendanceEvent::query()->create([
            'organization_id' => Demo::org(), 'employee_id' => Demo::emp($persona), 'kind' => $kind,
            'occurred_at' => now(), 'received_at' => now(), 'source' => 'WEB', 'flags' => [],
        ]);
    }

    protected function enrollmentCode(string $persona, string $code = 'TEST-CODE', int $minutes = 10): EnrollmentCode
    {
        return EnrollmentCode::query()->create([
            'organization_id' => Demo::org(), 'employee_id' => Demo::emp($persona),
            'code_hash' => EnrollmentCode::hashFor($code), 'expires_at' => now()->addMinutes($minutes),
        ]);
    }

    /** Check the persona in and enroll a fresh device. @return array{deviceId:string,deviceCredential:string} */
    protected function enroll(string $persona = 'ali', string $code = 'TEST-CODE'): array
    {
        $this->attendance($persona);
        $this->enrollmentCode($persona, $code);

        return $this->postApi('/agent/enroll', ['code' => $code, 'publicKey' => 'pk', 'acknowledgedPolicyVersion' => 3, 'hostname' => 'TEST-PC'])
            ->assertOk()->json();
    }

    protected function openSession(string $credential): string
    {
        $this->t0 = now()->copy();

        return $this->postApi('/agent/sessions', ['deviceCredential' => $credential])->assertOk()->json('session.id');
    }

    /** Enroll, start a session at a frozen instant and move $minutes forward. @return array{0:string,1:string,2:string} credential, session id, device id */
    protected function running(int $minutes = 5, string $persona = 'ali', string $code = 'TEST-CODE'): array
    {
        $this->freeze();
        $device = $this->enroll($persona, $code);
        $session = $this->openSession($device['deviceCredential']);
        $this->travel($minutes)->minutes();

        return [$device['deviceCredential'], $session, $device['deviceId']];
    }

    /** One-minute event; event N covers minute N of the session. */
    protected function ev(int $seq, array $extra = []): array
    {
        return array_merge([
            'eventId' => "e-$seq", 'seq' => $seq, 'kind' => 'APP_INTERVAL',
            'start' => $this->t0->copy()->addMinutes($seq - 1)->toIso8601ZuluString(), 'durationMs' => 60000, 'app' => 'design.exe',
        ], $extra);
    }

    protected function iso(Carbon $at): string
    {
        return $at->copy()->utc()->toIso8601ZuluString();
    }

    protected function batch(string $credential, string $sessionId, array $events, array $extra = []): TestResponse
    {
        return $this->postApi('/agent/batches', array_merge(['deviceCredential' => $credential, 'sessionId' => $sessionId, 'schemaVersion' => 1, 'events' => $events], $extra));
    }

    protected function killSwitch(bool $on = true): void
    {
        Organization::query()->findOrFail(Demo::org())->putSetting('agentKillSwitch', $on);
    }

    /** A device with a known credential, created directly. */
    protected function device(string $persona, string $credential, string $host = 'FIXTURE-PC'): Device
    {
        return Device::query()->create([
            'organization_id' => Demo::org(), 'employee_id' => Demo::emp($persona), 'hostname' => $host, 'agent_version' => '1.0.3', 'status' => 'ACTIVE',
            'credential_hash' => AuthenticateDevice::hash($credential), 'enrolled_at' => now()->subDays(30), 'policy_version' => 3, 'next_seq' => 1,
        ]);
    }

    /** A stopped, real (non-simulated) session created directly. */
    protected function pastSession(string $persona, array $extra = []): TrackingSession
    {
        $device = Device::query()->withoutGlobalScopes()->where('employee_id', Demo::emp($persona))->first()
            ?? $this->device($persona, 'cred-'.$persona.'-'.uniqid());
        $start = now()->subHours(3);

        return TrackingSession::query()->create(array_merge([
            'organization_id' => Demo::org(), 'employee_id' => Demo::emp($persona), 'device_id' => $device->id, 'state' => 'STOPPED',
            'simulated' => false, 'started_at' => $start, 'ended_at' => $start->copy()->addMinutes(120), 'stop_reason' => 'EMPLOYEE_STOP',
            'authorization_expires_at' => $start->copy()->addMinutes(120), 'last_heartbeat_at' => $start->copy()->addMinutes(120), 'policy_version' => 3,
            'active_minutes' => 100, 'idle_minutes' => 10, 'paused_minutes' => 5, 'unknown_minutes' => 5,
        ], $extra));
    }

    protected function shot(TrackingSession $session, array $extra = []): Screenshot
    {
        return Screenshot::query()->create(array_merge([
            'organization_id' => Demo::org(), 'session_id' => $session->id, 'employee_id' => $session->employee_id,
            'capture_at' => $session->started_at->copy()->addMinutes(10), 'monitor' => 'Display 1', 'restricted' => false,
        ], $extra));
    }
}
