<?php

namespace Tests\Feature\Monitoring;

use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\IdleLabel;
use App\Models\Notification;
use App\Models\PolicyAcknowledgement;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use Database\Seeders\Demo;
use Tests\TestCase;

/** Portal view of authorized tracking and screenshot evidence (specification sections 3, 10, 11; AC01). */
class TrackingPortalTest extends TestCase
{
    use AgentHelpers;

    public function test_me_shows_status_policy_and_devices(): void
    {
        $this->freeze();
        $this->attendance('fatima');
        $me = $this->as('fatima')->getApi('/tracking/me')->assertOk();
        $me->assertJsonPath('employeeId', $this->emp('fatima'))->assertJsonPath('acknowledged', true)->assertJsonPath('checkedIn', true)
            ->assertJsonPath('policy.version', 3)->assertJsonPath('pendingPolicy.version', 4)->assertJsonPath('currentActivity', [])
            ->assertJsonPath('devices.0.hostname', 'LP-WS-08')->assertJsonMissingPath('current')->assertJsonStructure(['acknowledgedAt']);

        $this->attendance('fatima', 'BREAK_START');
        $this->getApi('/tracking/me')->assertJsonPath('checkedIn', false);
        $this->assertApiError($this->as('nadia')->getApi('/tracking/me'), 404, 'NOT_FOUND');

        $notice = $this->as('nadia')->getApi('/privacy/notice')->assertOk();
        $notice->assertJsonPath('isEmployee', false)->assertJsonPath('acknowledged', false)->assertJsonPath('monitoring.version', 3)
            ->assertJsonPath('pendingMonitoring.version', 4)->assertJsonPath('retention.type', 'RETENTION')->assertJsonPath('organization', 'Legacy Pixels');
        $this->as('ali')->getApi('/privacy/notice')->assertJsonPath('isEmployee', true)->assertJsonPath('acknowledged', true);
    }

    public function test_acknowledging_requires_the_current_policy_version(): void
    {
        PolicyAcknowledgement::query()->where('employee_id', $this->emp('usman'))->where('policy_type', 'MONITORING')->delete();
        $this->as('usman')->getApi('/tracking/me')->assertJsonPath('acknowledged', false);

        $stale = $this->assertApiError($this->postApi('/tracking/me/acknowledge', ['version' => 2]), 409, 'VERSION_CONFLICT');
        $stale->assertJsonPath('latest.version', 3);
        $this->postApi('/tracking/me/acknowledge', ['version' => 3])->assertOk()->assertExactJson(['ok' => true]);
        $this->postApi('/tracking/me/acknowledge', ['version' => 3])->assertOk(); // repeating is harmless
        $this->getApi('/tracking/me')->assertJsonPath('acknowledged', true);
        $this->assertSame(1, PolicyAcknowledgement::query()->where('employee_id', $this->emp('usman'))->where('policy_type', 'MONITORING')->count());
        $this->assertTrue(AuditEvent::query()->where('action', 'policy.acknowledge')->where('actor_id', $this->usr('usman'))->exists());
        $this->assertApiError($this->as('nadia')->postApi('/tracking/me/acknowledge', ['version' => 3]), 403, 'FORBIDDEN');
    }

    public function test_sessions_are_visible_to_the_employee_and_within_summary_scope_only(): void
    {
        $session = $this->pastSession('ali');
        $this->shot($session);
        $own = $this->as('ali')->getApi('/tracking/sessions')->assertOk();
        $row = collect($own->json())->firstWhere('id', $session->id);
        $this->assertSame(['Ali Hassan', 'LP-WS-07', 0, 100, 'STOPPED'], [$row['employeeName'], $row['deviceHostname'], $row['gapCount'], $row['activeMinutes'], $row['state']]);
        $this->assertArrayNotHasKey('simulated', $row);
        $this->getApi("/tracking/sessions/{$session->id}")->assertOk()->assertJsonPath('isOwn', true)->assertJsonPath('screenshotsVisible', true)->assertJsonCount(1, 'screenshots');

        // AC01: a colleague cannot read them by changing ids.
        $this->as('fatima');
        $this->assertApiError($this->getApi('/tracking/sessions?employeeId='.$this->emp('ali')), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/tracking/sessions/{$session->id}"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/tracking/sessions/not-a-uuid'), 404, 'NOT_FOUND');
        $this->assertNotContains($session->id, collect($this->getApi('/tracking/sessions')->json())->pluck('id'));
        // Neither can an administrator without a monitoring grant, nor an auditor.
        $this->assertApiError($this->as('bilal')->getApi("/tracking/sessions/{$session->id}"), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('nadia')->getApi('/tracking/sessions?employeeId='.$this->emp('ali')), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/tracking/sessions'), 404, 'NOT_FOUND');

        // The manager sees the summary of a team member, but no images.
        $this->as('hamza');
        $this->assertContains($session->id, collect($this->getApi('/tracking/sessions?employeeId='.$this->emp('ali'))->assertOk()->json())->pluck('id'));
        $detail = $this->getApi("/tracking/sessions/{$session->id}")->assertOk();
        $detail->assertJsonPath('isOwn', false)->assertJsonPath('screenshotsVisible', false)->assertJsonPath('screenshots', [])->assertJsonPath('session.activeMinutes', 100);
        // Date filter (business dates in the organization timezone) and generic paging.
        $this->assertSame([], $this->getApi('/tracking/sessions?employeeId='.$this->emp('ali').'&from=2020-01-01&to=2020-01-31')->assertOk()->json());
        $this->assertApiError($this->getApi('/tracking/sessions?from=31-01-2020'), 400, 'VALIDATION_ERROR');
        $this->getApi('/tracking/sessions?employeeId='.$this->emp('ali').'&limit=1')->assertOk()->assertJsonCount(1, 'items');

        // The owner holds the evidence capability: metadata is listed.
        $this->as('ayesha')->getApi("/tracking/sessions/{$session->id}")->assertOk()->assertJsonPath('screenshotsVisible', true)->assertJsonCount(1, 'screenshots');
    }

    public function test_team_summaries_respect_scope_and_never_expose_evidence_access_by_default(): void
    {
        $session = $this->pastSession('ali');
        $this->pastSession('omar', ['started_at' => now()->subHours(8), 'ended_at' => now()->subHours(7)]);

        $team = $this->as('hamza')->getApi('/tracking/team')->assertOk();
        $team->assertJsonPath('evidenceAccess', false)->assertJsonPath('timezone', 'Asia/Karachi')->assertJsonStructure(['from', 'to', 'rows']);
        $rows = collect($team->json('rows'))->keyBy('employeeName');
        $this->assertTrue($rows->has('Ali Hassan') && $rows->has('Fatima Noor'));
        $this->assertFalse($rows->has('Hamza Qureshi') || $rows->has('Omar Farooq') || $rows->has('Kamran Shah'));
        $ali = $rows['Ali Hassan'];
        $this->assertGreaterThanOrEqual(1, $ali['sessions']);
        $this->assertGreaterThanOrEqual(100, $ali['activeMinutes']);
        $this->assertSame('LP-WS-07', $ali['device']['hostname']);
        $this->assertLessThanOrEqual(100, $ali['coveragePct']);
        $this->assertArrayNotHasKey('screenshots', $ali);

        $org = $this->as('sana')->getApi('/tracking/team')->assertOk()->assertJsonPath('evidenceAccess', false);
        $this->assertContains('Omar Farooq', collect($org->json('rows'))->pluck('employeeName'));
        $this->assertSame(['Ali Hassan', 'Fatima Noor', 'Hamza Qureshi', 'Zara Khan'],
            collect($this->getApi('/tracking/team?teamId='.$this->id('team-design'))->json('rows'))->pluck('employeeName')->sort()->values()->all());
        $this->as('ayesha')->getApi('/tracking/team')->assertOk()->assertJsonPath('evidenceAccess', true);

        foreach (['ali', 'bilal', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/tracking/team'), 403, 'FORBIDDEN');
        }
        $this->assertNotNull($session);
    }

    public function test_portal_start_is_a_demo_simulation_and_controls_follow_the_state_machine(): void
    {
        $this->freeze();
        $this->attendance('fatima');
        $this->as('fatima');

        config(['portal.dev_login' => false]);
        $this->assertApiError($this->postApi('/tracking/sessions/new/control', ['action' => 'start']), 422, 'POLICY_BLOCKED');
        config(['portal.dev_login' => true]);
        $this->killSwitch();
        $this->assertApiError($this->postApi('/tracking/sessions/new/control', ['action' => 'start']), 422, 'POLICY_BLOCKED');
        $this->killSwitch(false);

        $started = $this->postApi('/tracking/sessions/new/control', ['action' => 'start'])->assertOk();
        $started->assertJsonPath('state', 'ACTIVE')->assertJsonPath('employeeName', 'Fatima Noor')->assertJsonPath('deviceHostname', 'LP-WS-08')->assertJsonPath('activeMinutes', 0);
        $id = $started->json('id');
        $this->assertTrue(TrackingSession::query()->findOrFail($id)->simulated);
        $this->getApi('/tracking/me')->assertJsonPath('current.id', $id);

        $this->travel(10)->minutes();
        $this->assertApiError($this->postApi("/tracking/sessions/$id/control", ['action' => 'resume']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/tracking/sessions/$id/control", ['action' => 'explode']), 400, 'VALIDATION_ERROR');
        $this->postApi("/tracking/sessions/$id/control", ['action' => 'pause'])->assertOk()->assertJsonPath('state', 'PAUSED')->assertJsonPath('activeMinutes', 10);
        $this->travel(5)->minutes();
        $this->postApi("/tracking/sessions/$id/control", ['action' => 'resume'])->assertOk()->assertJsonPath('state', 'ACTIVE')->assertJsonPath('pausedMinutes', 5);
        $this->travel(3)->minutes();

        // Only the employee controls their own session.
        $this->assertApiError($this->as('ali')->postApi("/tracking/sessions/$id/control", ['action' => 'stop']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/tracking/sessions/$id/control", ['action' => 'pause']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi('/tracking/sessions/'.$this->id('nope').'/control', ['action' => 'pause']), 404, 'NOT_FOUND');

        $stopped = $this->as('fatima')->postApi("/tracking/sessions/$id/control", ['action' => 'stop'])->assertOk();
        $stopped->assertJsonPath('state', 'STOPPED')->assertJsonPath('activeMinutes', 13)->assertJsonPath('pausedMinutes', 5)->assertJsonStructure(['endedAt']);
        $this->assertApiError($this->postApi("/tracking/sessions/$id/control", ['action' => 'stop']), 409, 'INVALID_TRANSITION');
        foreach (['start', 'pause', 'resume', 'stop'] as $action) {
            $this->assertTrue(AuditEvent::query()->where('action', "tracking.session.$action")->where('target_id', $id)->exists(), $action);
        }

        // Starting again takes over nothing (the previous one is closed) and needs a check-in.
        $this->attendance('fatima', 'CHECK_OUT');
        $this->assertApiError($this->postApi('/tracking/sessions/new/control', ['action' => 'start']), 422, 'POLICY_BLOCKED');
    }

    public function test_idle_intervals_are_labelled_by_their_owner_only(): void
    {
        $session = $this->pastSession('ali');
        $idle = IdleLabel::query()->create(['organization_id' => Demo::org(), 'session_id' => $session->id, 'start_at' => $session->started_at->copy()->addMinutes(20), 'end_at' => $session->started_at->copy()->addMinutes(30)]);

        $this->as('ali');
        $this->assertApiError($this->postApi("/tracking/idle/{$idle->id}/label", ['label' => 'NAP']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/tracking/idle/{$idle->id}/label", ['label' => 'OTHER', 'note' => ' ']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.note', 'Describe the activity.');
        $this->postApi("/tracking/idle/{$idle->id}/label", ['label' => 'MEETING', 'note' => 'Client call'])->assertOk()
            ->assertJsonPath('label', 'MEETING')->assertJsonPath('note', 'Client call')->assertJsonPath('sessionId', $session->id);
        $this->getApi("/tracking/sessions/{$session->id}")->assertJsonPath('idle.0.label', 'MEETING');

        $this->assertApiError($this->as('fatima')->postApi("/tracking/idle/{$idle->id}/label", ['label' => 'BREAK']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/tracking/idle/{$idle->id}/label", ['label' => 'BREAK']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi('/tracking/idle/'.$this->id('nope').'/label', ['label' => 'BREAK']), 404, 'NOT_FOUND');
        $this->as('hamza')->getApi("/tracking/sessions/{$session->id}")->assertJsonPath('idle.0.note', 'Client call'); // context for the reviewer
    }

    /* ------------------------------------------------------------ evidence */

    private function denials(Screenshot $shot, string $persona): int
    {
        return AuditEvent::query()->where('action', 'monitoring.evidence.read')->where('target_id', $shot->id)->where('result', 'DENIED')->where('actor_id', $this->usr($persona))->count();
    }

    public function test_evidence_reads_need_the_capability_and_a_reason_and_are_audited(): void
    {
        $shot = $this->shot($this->pastSession('ali'));
        $path = "/tracking/screenshots/{$shot->id}";

        // The employee always sees their own capture, without a reason.
        $own = $this->as('ali')->getApi($path)->assertOk();
        $own->assertJsonPath('screenshot.id', $shot->id)->assertJsonPath('employeeName', 'Ali Hassan')->assertJsonPath('screenshot.restricted', false);
        $this->assertIsInt($own->json('seed'));

        // AC01: colleague, manager and an administrator without the grant are refused — and audited.
        foreach (['fatima', 'hamza', 'bilal', 'sana'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi("$path?reason=Just+curious+about+it"), 403, 'FORBIDDEN');
            $this->assertSame(1, $this->denials($shot, $persona), $persona);
        }
        $this->assertApiError($this->as('nadia')->getApi("$path?reason=Audit+sample+check"), 403, 'FORBIDDEN');

        // The owner has the capability but must give a reason.
        $this->as('ayesha');
        $this->assertApiError($this->getApi($path), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['reason']]);
        $this->assertApiError($this->getApi("$path?reason=abc"), 400, 'VALIDATION_ERROR');
        $this->assertSame(2, $this->denials($shot, 'ayesha'));
        $this->getApi("$path?reason=Investigating+heartbeat+gap")->assertOk()->assertJsonPath('screenshot.id', $shot->id)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertTrue(AuditEvent::query()->where('action', 'monitoring.evidence.read')->where('target_id', $shot->id)->where('result', 'SUCCESS')
            ->where('actor_id', $this->usr('ayesha'))->where('reason', 'Investigating heartbeat gap')->exists());

        $this->assertApiError($this->getApi('/tracking/screenshots/'.$this->id('nope')), 404, 'NOT_FOUND');
    }

    public function test_request_to_restrict_hides_the_capture_immediately_and_notifies_the_owner(): void
    {
        $shot = $this->shot($this->pastSession('ali'));
        $path = "/tracking/screenshots/{$shot->id}";
        // An auditor with an explicit, separate evidence grant (but not the restriction capability).
        CapabilityGrant::query()->create([
            'organization_id' => Demo::org(), 'user_id' => $this->usr('nadia'), 'permission' => 'monitoring.evidence.read:organization',
            'valid_from' => now()->subDay()->toDateString(), 'reason' => 'Quarterly evidence audit', 'approved_by' => $this->usr('ayesha'),
        ]);
        $this->as('nadia')->getApi("$path?reason=Quarterly+evidence+audit")->assertOk();

        $this->assertApiError($this->as('fatima')->postApi("$path/restrict-request", ['reason' => 'Not mine at all']), 403, 'FORBIDDEN');
        $this->as('ali');
        $this->assertApiError($this->postApi("$path/restrict-request", ['reason' => 'no']), 400, 'VALIDATION_ERROR');
        $this->postApi("$path/restrict-request", ['reason' => 'My banking page was visible'])->assertOk()->assertJsonPath('restricted', true)->assertJsonPath('id', $shot->id);

        $this->assertTrue(Notification::query()->where('user_id', $this->usr('ayesha'))->where('kind', 'SECURITY')->where('title', 'Screenshot restriction requested')->where('mandatory', true)->exists());
        $this->assertTrue(AuditEvent::query()->where('action', 'monitoring.evidence.restrict_request')->where('target_id', $shot->id)->exists());

        $this->getApi($path)->assertOk()->assertJsonPath('screenshot.restricted', true); // still the employee's own capture
        $this->assertApiError($this->as('nadia')->getApi("$path?reason=Quarterly+evidence+audit"), 403, 'FORBIDDEN');
        $this->assertSame(1, $this->denials($shot, 'nadia'));
        $this->as('ayesha')->getApi("$path?reason=Privacy+review+of+request")->assertOk(); // the designated reviewer
    }
}
