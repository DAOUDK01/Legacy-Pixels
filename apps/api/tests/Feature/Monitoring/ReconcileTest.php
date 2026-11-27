<?php

namespace Tests\Feature\Monitoring;

use App\Models\ActivityEvent;
use App\Models\AuditEvent;
use App\Models\CoverageGap;
use App\Models\Notification;
use App\Models\TrackingSession;
use App\Support\Ctx;
use Tests\TestCase;

/** tracking:reconcile — heartbeat and lease supervision (specification sections 10, 12; AC06). */
class ReconcileTest extends TestCase
{
    use AgentHelpers;

    private function reconcile(): void
    {
        Ctx::get()->reset(); // a console run has no request principal
        $this->artisan('tracking:reconcile')->assertSuccessful();
    }

    private function syncNotices(string $title): int
    {
        return Notification::query()->where('user_id', $this->usr('fatima'))->where('kind', 'SYNC_FAILURE')->where('title', $title)->count();
    }

    public function test_a_silent_agent_becomes_unknown_coverage_never_idle_and_recovers_with_real_data(): void
    {
        [$cred, $session] = $this->running(2, 'fatima');
        $this->batch($cred, $session, [$this->ev(1), $this->ev(2)])->assertOk();
        $lease = fn () => $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred]);
        $lease()->assertOk();

        $this->reconcile();
        $this->assertSame(0, CoverageGap::query()->where('session_id', $session)->count());

        // The lease keeps being refreshed but telemetry stops for four minutes.
        $this->travel(2)->minutes();
        $lease()->assertOk();
        $this->travel(2)->minutes();
        $lease()->assertOk();
        $this->reconcile();
        $gap = CoverageGap::query()->where('session_id', $session)->sole();
        $this->assertSame('HEARTBEAT_TIMEOUT', $gap->reason);
        $this->assertEquals([$this->t0->copy()->addMinutes(2), $this->t0->copy()->addMinutes(6)], [$gap->start_at, $gap->end_at]);
        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame([4, 0, 2, 'ACTIVE', false], [$row->unknown_minutes, $row->idle_minutes, $row->active_minutes, $row->state, $row->offline]);
        $this->assertSame(1, $this->syncNotices('Tracking coverage gap'));

        $this->travel(1)->minutes();
        $this->reconcile(); // the same outage grows; no second notice
        $this->assertEquals($this->t0->copy()->addMinutes(7), CoverageGap::query()->where('session_id', $session)->sole()->end_at);
        $this->assertSame(1, $this->syncNotices('Tracking coverage gap'));
        $this->as('fatima')->getApi("/tracking/sessions/$session")->assertOk()->assertJsonPath('session.gapCount', 1)->assertJsonPath('session.unknownMinutes', 5)->assertJsonPath('gaps.0.reason', 'HEARTBEAT_TIMEOUT');

        // The spooled minutes 3-5 arrive: only what they cover is recovered; minutes 6-7 stay unknown.
        $this->batch($cred, $session, [$this->ev(3), $this->ev(4), $this->ev(5)])->assertOk()->assertJsonPath('accepted', ['e-3', 'e-4', 'e-5']);
        $gap = CoverageGap::query()->where('session_id', $session)->sole();
        $this->assertEquals([$this->t0->copy()->addMinutes(5), $this->t0->copy()->addMinutes(7)], [$gap->start_at, $gap->end_at]);
        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame([2, 0, 5], [$row->unknown_minutes, $row->idle_minutes, $row->active_minutes]);
        $this->assertSame(5, ActivityEvent::query()->where('session_id', $session)->count());
    }

    public function test_an_expired_lease_goes_offline_and_the_session_stops_after_the_offline_allowance(): void
    {
        [$cred, $session] = $this->running(6, 'fatima');

        $this->reconcile(); // lease (5 min) expired, still inside the 15 minute offline allowance
        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(['ACTIVE', true], [$row->state, $row->offline]);
        $this->assertSame('LEASE_EXPIRED', CoverageGap::query()->where('session_id', $session)->sole()->reason);

        $this->travel(4)->minutes();
        $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('collect', true); // back online in time
        $this->assertFalse(TrackingSession::query()->findOrFail($session)->offline);

        $this->travel(16)->minutes();
        $this->reconcile();
        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(['STOPPED', 'LEASE_EXPIRED', true], [$row->state, $row->stop_reason, $row->offline]);
        $this->assertEquals($this->t0->copy()->addMinutes(25), $row->ended_at); // last authorization + offline allowance
        $this->assertSame(0, $row->idle_minutes);
        $this->assertSame(25, $row->unknown_minutes); // nothing was ever reported: all of it is unknown, none of it worked
        $this->assertSame(0, $row->active_minutes);
        $this->assertSame(1, $this->syncNotices('Tracking stopped'));
        $this->assertTrue(AuditEvent::query()->where('action', 'tracking.session.stop')->where('target_id', $session)->where('actor_type', 'SERVICE')->exists());

        $this->reconcile(); // idempotent
        $this->assertSame(1, $this->syncNotices('Tracking stopped'));
        $this->assertApiError($this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred]), 409, 'INVALID_TRANSITION');
    }

    public function test_paused_and_simulated_sessions_get_no_coverage_gaps(): void
    {
        [$cred, $session] = $this->running(1, 'fatima');
        $this->as('fatima')->postApi("/tracking/sessions/$session/control", ['action' => 'pause'])->assertOk();
        $this->attendance('usman');
        $simulated = $this->as('usman')->postApi('/tracking/sessions/new/control', ['action' => 'start'])->assertOk()->json('id');

        $this->travel(8)->minutes();
        $this->reconcile();
        $this->assertSame(0, CoverageGap::query()->whereIn('session_id', [$session, $simulated])->count());
        $this->assertSame('PAUSED', TrackingSession::query()->findOrFail($session)->state);
        $sim = TrackingSession::query()->findOrFail($simulated);
        $this->assertSame(['ACTIVE', 8], [$sim->state, $sim->active_minutes]);

        $this->travel(30)->minutes();
        $this->reconcile();
        $paused = TrackingSession::query()->findOrFail($session);
        $this->assertSame(['STOPPED', 'LEASE_EXPIRED', 0], [$paused->state, $paused->stop_reason, $paused->unknown_minutes]); // an abandoned pause still ends
        $this->assertSame('ACTIVE', TrackingSession::query()->findOrFail($simulated)->state);
        $this->assertNotNull($cred);
    }
}
