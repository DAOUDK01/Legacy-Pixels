<?php

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\Privacy;
use App\Models\ActivityEvent;
use App\Models\CoverageGap;
use App\Models\Device;
use App\Models\IdleLabel;
use App\Models\MediaAsset;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use Database\Seeders\Demo;
use Tests\TestCase;

/** Agent sessions and ingestion (specification sections 10-12; AC05, AC06). Ports mock/handlers/agent.test.ts. */
class AgentIngestionTest extends TestCase
{
    use AgentHelpers;

    private function activity(string $sessionId): array
    {
        return $this->as('ali')->getApi("/tracking/sessions/$sessionId")->assertOk()->json('activity');
    }

    public function test_replaying_a_batch_twice_creates_no_duplicates(): void
    {
        [$cred, $session] = $this->running();
        $events = [$this->ev(1), $this->ev(2)];

        $first = $this->batch($cred, $session, $events, ['batchId' => 'b1'])->assertOk();
        $second = $this->batch($cred, $session, $events, ['batchId' => 'b1'])->assertOk();

        $first->assertJsonPath('accepted', ['e-1', 'e-2'])->assertJsonPath('batchId', 'b1')->assertJsonPath('nextExpectedSeq', 3);
        $second->assertJsonPath('accepted', [])->assertJsonPath('duplicates', ['e-1', 'e-2'])->assertJsonPath('nextExpectedSeq', 3);
        $this->assertSame(2, ActivityEvent::query()->where('session_id', $session)->count());
        $row = collect($this->activity($session))->firstWhere('label', 'design.exe');
        $this->assertSame(['label' => 'design.exe', 'kind' => 'APP', 'minutes' => 2], $row);
    }

    public function test_sequence_gaps_create_unknown_coverage_instead_of_invented_events(): void
    {
        [$cred, $session] = $this->running();

        $this->batch($cred, $session, [$this->ev(1), $this->ev(5)])->assertOk()->assertJsonPath('nextExpectedSeq', 6)->assertJsonPath('accepted', ['e-1', 'e-5']);

        $gap = CoverageGap::query()->where('session_id', $session)->where('reason', 'SEQUENCE_GAP')->firstOrFail();
        $this->assertEquals($this->t0->copy()->addMinutes(1), $gap->start_at);
        $this->assertEquals($this->t0->copy()->addMinutes(4), $gap->end_at);
        $this->assertSame(2, ActivityEvent::query()->where('session_id', $session)->count()); // nothing fabricated
        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(3, $row->unknown_minutes);
        $this->assertSame(0, $row->idle_minutes);
        $this->assertSame(5, $row->active_minutes + $row->idle_minutes + $row->paused_minutes + $row->unknown_minutes);

        // The missing events arrive late: the gap is recovered with real evidence only.
        $this->batch($cred, $session, [$this->ev(2), $this->ev(3), $this->ev(4)])->assertOk()->assertJsonPath('accepted', ['e-2', 'e-3', 'e-4'])->assertJsonPath('nextExpectedSeq', 6);
        $this->assertSame(0, CoverageGap::query()->where('session_id', $session)->count());
        $this->assertSame(0, TrackingSession::query()->findOrFail($session)->unknown_minutes);
    }

    public function test_rejects_events_outside_session_authority_and_strips_urls_to_domains(): void
    {
        [$cred, $session] = $this->running();
        $old = $this->ev(1, ['start' => $this->iso(now()->subHour())]);
        $url = $this->ev(2, ['kind' => 'DOMAIN_INTERVAL', 'app' => null, 'domain' => 'https://figma.com/file/secret?x=1#y']);

        $r = $this->batch($cred, $session, [$old, $url])->assertOk();

        $r->assertJsonPath('rejected', [['eventId' => 'e-1', 'reason' => 'OUTSIDE_SESSION_AUTHORITY']])->assertJsonPath('accepted', ['e-2']);
        $this->assertSame('figma.com', collect($this->activity($session))->firstWhere('kind', 'DOMAIN')['label']);
        $this->assertSame(['figma.com'], ActivityEvent::query()->where('session_id', $session)->pluck('domain')->all());
        $this->assertSame(0, CoverageGap::query()->where('session_id', $session)->count()); // a rejected event is not a missing one
        $this->assertSame('drive.google.com', Privacy::domainOnly('drive.google.com/drive/u/0'));
        $this->assertNull(Privacy::domainOnly('not a url'));
    }

    public function test_accepts_nothing_after_stop_and_a_revoked_device_cannot_start_another_session(): void
    {
        [$cred, $session, $deviceId] = $this->running();
        $this->postApi("/agent/sessions/$session/stop", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('session.state', 'STOPPED');

        $late = $this->ev(1, ['start' => $this->iso(now()->addMinutes(5))]);
        $this->batch($cred, $session, [$late])->assertOk()->assertJsonPath('accepted', []);
        $this->assertSame(0, ActivityEvent::query()->where('session_id', $session)->count());

        Device::query()->findOrFail($deviceId)->forceFill(['status' => 'REVOKED'])->save();
        $this->assertApiError($this->postApi('/agent/sessions', ['deviceCredential' => $cred]), 401, 'AUTH_REQUIRED');
    }

    public function test_kill_switch_stops_collection_at_the_next_lease_refresh(): void
    {
        [$cred, $session] = $this->running(1);
        $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('collect', true)->assertJsonPath('state', 'ACTIVE');

        $this->killSwitch();
        $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('collect', false)->assertJsonPath('reason', 'KILL_SWITCH');
        $this->assertSame('KILL_SWITCH', TrackingSession::query()->findOrFail($session)->stop_reason);
        $this->assertApiError($this->postApi('/agent/sessions', ['deviceCredential' => $cred]), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred]), 409, 'INVALID_TRANSITION');
        $this->getApi('/agent/config', ['Authorization' => "Bearer $cred"])->assertOk()->assertJsonPath('killSwitch', true);
    }

    /* ------------------------------------------------------------ AC05 */

    public function test_zero_events_are_accepted_while_paused_and_pause_windows_stay_closed(): void
    {
        [$cred, $session] = $this->running(2);
        $this->as('ali')->postApi("/tracking/sessions/$session/control", ['action' => 'pause'])->assertOk()->assertJsonPath('state', 'PAUSED');
        $pausedAt = now()->copy();

        $this->travel(3)->minutes();
        // The agent had not heard about the pause yet and kept collecting for minute 3.
        $this->batch($cred, $session, [$this->ev(3)])->assertOk()->assertJsonPath('accepted', [])
            ->assertJsonPath('rejected', [['eventId' => 'e-3', 'reason' => 'OUTSIDE_SESSION_AUTHORITY']]);
        $this->assertSame(0, ActivityEvent::query()->where('session_id', $session)->count());
        $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('collect', false)->assertJsonPath('state', 'PAUSED');

        $this->postApi("/tracking/sessions/$session/control", ['action' => 'resume'])->assertOk()->assertJsonPath('state', 'ACTIVE');
        $this->travel(2)->minutes();
        $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('collect', true);

        // Data from before the pause and after the resume is fine; anything claiming the pause is not.
        $r = $this->batch($cred, $session, [$this->ev(4), $this->ev(2), $this->ev(6)])->assertOk();
        $r->assertJsonPath('accepted', ['e-2', 'e-6'])->assertJsonPath('rejected', [['eventId' => 'e-4', 'reason' => 'OUTSIDE_SESSION_AUTHORITY']]);

        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(3, $row->paused_minutes);
        $this->assertSame(7, $row->active_minutes + $row->idle_minutes + $row->paused_minutes + $row->unknown_minutes);
        $this->assertEquals($pausedAt, \Illuminate\Support\Carbon::parse($row->pause_windows[0]['from']));
    }

    public function test_nothing_is_accepted_after_the_lease_and_offline_allowance_expire(): void
    {
        [$cred, $session] = $this->running(21); // lease 5 min, offline allowance 15 min from the last authorization

        $r = $this->batch($cred, $session, [$this->ev(2), $this->ev(21)])->assertOk();
        $r->assertJsonPath('accepted', ['e-2'])->assertJsonPath('rejected', [['eventId' => 'e-21', 'reason' => 'OUTSIDE_SESSION_AUTHORITY']]);

        $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('collect', false)->assertJsonPath('reason', 'LEASE_EXPIRED');
        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(['STOPPED', 'LEASE_EXPIRED'], [$row->state, $row->stop_reason]);
        $this->assertEquals($this->t0->copy()->addMinutes(15), $row->ended_at);
        $this->assertSame(0, $row->idle_minutes); // silence is unknown coverage, never idle
        $this->assertGreaterThan(0, $row->unknown_minutes);
        $this->assertApiError($this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred]), 409, 'INVALID_TRANSITION');
    }

    public function test_agent_reported_pause_and_idle_state_are_reflected_and_stop_collection(): void
    {
        [$cred, $session] = $this->running(1);
        $lease = fn (array $body) => $this->postApi("/agent/sessions/$session/lease", ['deviceCredential' => $cred] + $body)->assertOk();

        $lease(['idle' => true, 'pendingUploads' => 2])->assertJsonPath('state', 'IDLE')->assertJsonPath('collect', true);
        $this->assertSame(2, TrackingSession::query()->findOrFail($session)->pending_uploads);
        $lease(['idle' => false])->assertJsonPath('state', 'ACTIVE');
        $lease(['action' => 'pause'])->assertJsonPath('state', 'PAUSED')->assertJsonPath('collect', false);
        $lease([])->assertJsonPath('state', 'PAUSED'); // only an explicit employee action resumes
        $lease(['action' => 'resume'])->assertJsonPath('state', 'ACTIVE')->assertJsonPath('collect', true);
    }

    /* ------------------------------------------------------------ AC06 */

    public function test_out_of_order_stop_accepts_pending_authorized_data_but_no_new_collection(): void
    {
        [$cred, $session] = $this->running(3);
        $this->postApi("/agent/sessions/$session/stop", ['deviceCredential' => $cred, 'reason' => 'LOCK'])->assertOk();
        $this->postApi("/agent/sessions/$session/stop", ['deviceCredential' => $cred])->assertOk()->assertJsonPath('session.state', 'STOPPED'); // idempotent

        $this->travel(10)->minutes();
        $r = $this->batch($cred, $session, [$this->ev(1), $this->ev(2), $this->ev(4), $this->ev(12)])->assertOk();
        $r->assertJsonPath('accepted', ['e-1', 'e-2']);
        $this->assertSame(['OUTSIDE_SESSION_AUTHORITY', 'OUTSIDE_SESSION_AUTHORITY'], array_column($r->json('rejected'), 'reason'));

        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame('LOCK', $row->stop_reason);
        $this->assertSame(3, $row->active_minutes + $row->idle_minutes + $row->paused_minutes + $row->unknown_minutes); // no invented time
    }

    public function test_clock_skew_is_quarantined_and_shown_as_unknown_coverage(): void
    {
        [$cred, $session] = $this->running(5);
        $future = $this->ev(1, ['start' => $this->iso(now()->addMinutes(4)), 'app' => 'future.exe']);

        $r = $this->batch($cred, $session, [$future, $this->ev(2)])->assertOk();
        $r->assertJsonPath('accepted', ['e-2'])->assertJsonPath('rejected', [['eventId' => 'e-1', 'reason' => 'CLOCK_SKEW']]);
        $this->assertSame('QUARANTINED', ActivityEvent::query()->where('event_id', 'e-1')->value('reconciliation_status'));
        $this->assertTrue(CoverageGap::query()->where('session_id', $session)->where('reason', 'CLOCK_SKEW')->exists());
        $this->assertNull(collect($this->activity($session))->firstWhere('label', 'future.exe'));
        $this->assertSame(1, TrackingSession::query()->findOrFail($session)->unknown_minutes);

        // A replay does not store or count it again.
        $this->batch($cred, $session, [$future])->assertOk()->assertJsonPath('duplicates', ['e-1']);

        // A batch stamped by a device clock that is far off is ambiguous as a whole.
        $r = $this->batch($cred, $session, [$this->ev(3)], ['sentAt' => $this->iso(now()->subMinutes(10))])->assertOk();
        $r->assertJsonPath('accepted', [])->assertJsonPath('rejected.0.reason', 'CLOCK_SKEW');
    }

    public function test_oversized_batches_are_rejected_with_413(): void
    {
        [$cred, $session] = $this->running();
        $many = array_map(fn (int $i) => $this->ev($i, ['durationMs' => 0]), range(1, 501));
        $this->assertApiError($this->batch($cred, $session, $many), 413, 'FILE_TOO_LARGE');

        $fat = array_map(fn (int $i) => $this->ev($i, ['app' => str_repeat('a', 4000)]), range(1, 300));
        $this->assertApiError($this->batch($cred, $session, $fat), 413, 'FILE_TOO_LARGE');
        $this->assertSame(0, ActivityEvent::query()->where('session_id', $session)->count());
    }

    public function test_a_device_credential_cannot_touch_another_devices_session(): void
    {
        [$cred, $session] = $this->running();
        $this->device('fatima', 'other-credential');
        $other = ['deviceCredential' => 'other-credential'];

        $this->assertApiError($this->batch('other-credential', $session, [$this->ev(1)]), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/agent/sessions/$session/lease", $other), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/agent/sessions/$session/stop", $other), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/agent/screenshots', $other + ['sessionId' => $session, 'captureAt' => $this->iso(now()), 'suppressionReason' => 'x']), 404, 'NOT_FOUND');
        $this->assertApiError($this->batch($cred, $session, [$this->ev(1)], ['deviceId' => Demo::id('dev-fatima')]), 403, 'FORBIDDEN');
        $this->assertSame(0, ActivityEvent::query()->where('session_id', $session)->count());
        $this->assertSame('ACTIVE', TrackingSession::query()->findOrFail($session)->state);
    }

    public function test_invalid_events_are_rejected_with_a_reason(): void
    {
        [$cred, $session] = $this->running();
        $r = $this->batch($cred, $session, [
            $this->ev(1, ['kind' => 'KEYSTROKES']),
            $this->ev(2, ['start' => 'yesterday']),
            $this->ev(3, ['durationMs' => 16 * 60000]),
            $this->ev(4, ['policyVersion' => 2]),
            $this->ev(5, ['eventId' => '']),
            $this->ev(6, ['seq' => 'six']),
            $this->ev(7, ['start' => $this->iso($this->t0->copy()->subSeconds(60))]),
            $this->ev(3, ['eventId' => 'ok', 'policyVersion' => 3]),
        ])->assertOk();

        $this->assertEqualsCanonicalizing([
            ['eventId' => 'e-1', 'reason' => 'UNKNOWN_KIND'], ['eventId' => 'e-2', 'reason' => 'INVALID_INTERVAL'],
            ['eventId' => 'e-3', 'reason' => 'INVALID_INTERVAL'], ['eventId' => 'e-4', 'reason' => 'POLICY_VERSION_MISMATCH'],
            ['eventId' => '', 'reason' => 'MISSING_EVENT_ID'], ['eventId' => 'e-6', 'reason' => 'INVALID_SEQUENCE'],
            ['eventId' => 'e-7', 'reason' => 'PREDATES_ENROLLMENT'],
        ], $r->json('rejected'));
        $r->assertJsonPath('accepted', ['ok']);

        $this->assertApiError($this->batch($cred, $session, [], ['schemaVersion' => 2]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->batch($cred, $session, [], ['events' => 'nope']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->batch($cred, $session, [], ['windowTitle' => 'x']), 400, 'VALIDATION_ERROR');
    }

    public function test_only_executable_names_and_domains_are_stored_and_totals_never_exceed_the_session(): void
    {
        [$cred, $session] = $this->running(3);
        $this->batch($cred, $session, [
            $this->ev(1, ['app' => 'C:\\Program Files\\Adobe\\Photoshop.exe --open secret.psd', 'windowTitle' => 'Salary review', 'keys' => 'hunter2', 'clipboard' => 'x']),
            $this->ev(2, ['kind' => 'URL_UNAVAILABLE', 'app' => 'firefox.exe', 'domain' => 'private.example/path']),
            // Overlapping intervals from a misbehaving agent: three minutes claimed three times over.
            ...array_map(fn (int $i) => $this->ev(10 + $i, ['start' => $this->iso($this->t0), 'durationMs' => 180000, 'app' => "dup$i.exe"]), [1, 2, 3]),
            $this->ev(20, ['kind' => 'IDLE_INTERVAL', 'start' => $this->iso($this->t0->copy()->addMinute()), 'app' => null]),
            $this->ev(21, ['kind' => 'IDLE_INTERVAL', 'start' => $this->iso($this->t0->copy()->addMinutes(2)), 'app' => null]),
        ])->assertOk();

        $stored = ActivityEvent::query()->where('session_id', $session)->get();
        $this->assertContains('Photoshop.exe', $stored->pluck('app'));
        $this->assertNull($stored->firstWhere('kind', 'URL_UNAVAILABLE')->domain);
        $this->assertStringNotContainsString('secret', json_encode($stored->map->getAttributes()));
        $this->assertStringNotContainsString('hunter2', json_encode($stored->map->getAttributes()));

        $row = TrackingSession::query()->findOrFail($session);
        $this->assertSame(2, $row->idle_minutes);
        $this->assertSame(3, $row->active_minutes + $row->idle_minutes + $row->paused_minutes + $row->unknown_minutes);
        $apps = collect($this->activity($session))->where('kind', 'APP');
        $this->assertLessThanOrEqual(3, $apps->sum('minutes'));
        // Consecutive idle events form one candidate interval the employee can label.
        $this->assertSame(1, IdleLabel::query()->where('session_id', $session)->count());
    }

    public function test_compressed_batches_are_accepted_with_a_bounded_decoded_size(): void
    {
        [$cred, $session] = $this->running();
        $send = fn (array $body) => $this->call('POST', '/v1/agent/batches', [], [], [], [
            'HTTP_AUTHORIZATION' => "Bearer $cred", 'HTTP_CONTENT_ENCODING' => 'gzip', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], gzencode(json_encode($body)));

        $send(['sessionId' => $session, 'schemaVersion' => 1, 'events' => [$this->ev(1)]])->assertOk()->assertJsonPath('accepted', ['e-1']);
        $bomb = ['sessionId' => $session, 'schemaVersion' => 1, 'events' => [$this->ev(2, ['app' => str_repeat('a', 2 * 1024 * 1024)])]];
        $this->assertApiError($send($bomb), 413, 'FILE_TOO_LARGE');
    }

    /* ------------------------------------------------------------ sessions */

    public function test_start_requires_acknowledgement_and_an_attendance_interval_and_takeover_closes_the_prior_session(): void
    {
        $this->freeze();
        $this->device('hira', 'hira-credential');
        $start = fn () => $this->postApi('/agent/sessions', [], ['Authorization' => 'Bearer hira-credential']);

        $this->attendance('hira', 'CHECK_OUT');
        $this->assertApiError($start(), 422, 'POLICY_BLOCKED'); // not checked in
        $this->attendance('hira');
        \App\Models\PolicyAcknowledgement::query()->where('employee_id', $this->emp('hira'))->where('policy_type', 'MONITORING')->delete();
        $this->assertApiError($start(), 422, 'POLICY_BLOCKED'); // policy not acknowledged
        $this->as('hira')->postApi('/tracking/me/acknowledge', ['version' => 3])->assertOk();

        $first = $start()->assertOk()->assertJsonPath('session.state', 'ACTIVE')->assertJsonPath('session.policyVersion', 3)->json('session.id');
        $this->assertApiError($this->postApi('/agent/sessions', ['taskId' => $this->id('tsk-hero')], ['Authorization' => 'Bearer hira-credential']), 400, 'VALIDATION_ERROR');

        $this->device('hira', 'hira-laptop', 'LAPTOP');
        $second = $this->postApi('/agent/sessions', ['deviceCredential' => 'hira-laptop'])->assertOk()->json('session.id');
        $this->assertSame(['STOPPED', 'TAKEOVER'], TrackingSession::query()->whereKey($first)->get(['state', 'stop_reason'])->map->only(['state', 'stop_reason'])->map(fn ($r) => array_values($r))->first());
        $this->assertSame([$second], TrackingSession::query()->where('employee_id', $this->emp('hira'))->whereNull('ended_at')->pluck('id')->all());

        // A check-out ends the authorized interval at the next lease refresh.
        $this->attendance('hira', 'CHECK_OUT');
        $this->postApi("/agent/sessions/$second/lease", ['deviceCredential' => 'hira-laptop'])->assertOk()->assertJsonPath('collect', false)->assertJsonPath('reason', 'ATTENDANCE_ENDED');
    }

    public function test_device_principal_is_confined_to_agent_routes(): void
    {
        $this->assertApiError($this->getApi('/agent/config'), 401, 'AUTH_REQUIRED');
        $this->assertApiError($this->getApi('/agent/config', ['Authorization' => 'Bearer nope']), 401, 'AUTH_REQUIRED');
        $device = $this->enroll();
        $bearer = ['Authorization' => 'Bearer '.$device['deviceCredential']];

        $config = $this->getApi('/agent/config', $bearer)->assertOk();
        $config->assertJsonPath('deviceId', $device['deviceId'])->assertJsonPath('policyVersion', 3)->assertJsonPath('acknowledged', true)
            ->assertJsonPath('killSwitch', false)->assertJsonPath('leaseMinutes', 5)->assertJsonPath('limits.maxEventsPerBatch', 500)
            ->assertJsonPath('limits.maxBatchBytes', 1048576)->assertJsonPath('config.screenshotCadenceMinutes', 10);
        $this->assertContains('1Password.exe', $config->json('exclusions.apps'));

        foreach (['/tracking/me', '/devices', '/tracking/team', '/me'] as $path) {
            $this->assertApiError($this->getApi($path, $bearer), 401, 'AUTH_REQUIRED');
        }
    }

    public function test_captures_are_registered_only_inside_active_authority(): void
    {
        [$cred, $session] = $this->running(4);
        $post = fn (array $body) => $this->postApi('/agent/screenshots', ['deviceCredential' => $cred, 'sessionId' => $session] + $body);
        $media = MediaAsset::query()->create([
            'organization_id' => Demo::org(), 'category' => 'SCREENSHOT', 'name' => 'capture.png', 'mime_type' => 'image/png', 'size_bytes' => 10,
            'state' => 'AVAILABLE', 'uploader_id' => $this->emp('ali'),
        ]);

        $shot = $post(['captureAt' => $this->iso($this->t0->copy()->addMinutes(2)), 'mediaId' => $media->id, 'monitor' => 'Display 1'])->assertCreated();
        $shot->assertJsonPath('mediaId', $media->id)->assertJsonPath('restricted', false)->assertJsonPath('employeeId', $this->emp('ali'));
        $post(['captureAt' => $this->iso($this->t0->copy()->addMinutes(2)), 'mediaId' => $media->id, 'monitor' => 'Display 1'])->assertOk(); // retry
        $marker = $post(['captureAt' => $this->iso($this->t0->copy()->addMinutes(3)), 'suppressionReason' => 'Excluded application in foreground'])->assertCreated();
        $marker->assertJsonMissingPath('mediaId')->assertJsonPath('suppressionReason', 'Excluded application in foreground');
        $this->assertSame(2, TrackingSession::query()->findOrFail($session)->screenshot_count);

        $this->assertApiError($post(['captureAt' => $this->iso(now())]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($post(['captureAt' => $this->iso(now()), 'mediaId' => $this->id('nothing')]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($post(['captureAt' => $this->iso($this->t0->copy()->subMinutes(5)), 'suppressionReason' => 'before start']), 422, 'POLICY_BLOCKED');

        // No catch-up captures after a pause or a stop.
        $this->as('ali')->postApi("/tracking/sessions/$session/control", ['action' => 'pause'])->assertOk();
        $this->travel(1)->minutes();
        $this->assertApiError($post(['captureAt' => $this->iso(now()), 'suppressionReason' => 'while paused']), 422, 'POLICY_BLOCKED');
        $this->postApi("/agent/sessions/$session/stop", ['deviceCredential' => $cred])->assertOk();
        $this->travel(1)->minutes();
        $this->assertApiError($post(['captureAt' => $this->iso(now()), 'suppressionReason' => 'after stop']), 422, 'POLICY_BLOCKED');
        $this->assertSame(2, Screenshot::query()->where('session_id', $session)->count());
    }
}
