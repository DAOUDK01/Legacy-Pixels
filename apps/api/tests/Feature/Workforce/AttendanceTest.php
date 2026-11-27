<?php

namespace Tests\Feature\Workforce;

use App\Models\AttendanceEvent;
use App\Models\DailyAttendance;
use App\Models\PolicyVersion;
use App\Models\ShiftAssignment;
use App\Support\Tz;
use Illuminate\Support\Facades\Artisan;

/** Attendance screens, check-in/out and the daily calculation (specification section 8, AC01, AC04). */
class AttendanceTest extends WorkforceTestCase
{
    /* ------------------------------------------------------------------ reads */

    public function test_my_attendance_returns_days_today_and_totals(): void
    {
        $r = $this->as('ali')->getApi('/me/attendance')->assertOk();
        $r->assertJsonStructure([
            'employeeId', 'from', 'to', 'timezone', 'days',
            'today' => ['status', 'events', 'nextActions'],
            'totals' => ['scheduledMinutes', 'creditedMinutes', 'trackedMinutes', 'overtimeMinutes', 'late', 'absent', 'incomplete'],
        ]);
        $r->assertJsonPath('employeeId', $this->emp('ali'))->assertJsonPath('timezone', 'Asia/Karachi')
            ->assertJsonPath('to', $this->today())->assertJsonPath('from', $this->d(-13));

        $days = $r->json('days');
        $this->assertCount(14, $days);
        $this->assertSame($this->today(), $days[0]['businessDate']); // newest first
        $this->assertSame($this->d(-13), $days[13]['businessDate']);
        foreach ($days as $day) {
            $this->assertLessThanOrEqual($day['scheduledMinutes'], $day['creditedMinutes']);
            $this->assertContains($day['status'], ['PRESENT', 'LATE', 'ABSENT', 'LEAVE', 'HOLIDAY', 'INCOMPLETE', 'UNKNOWN', 'OFF']);
            $this->assertIsArray($day['flags']);
        }
        $this->assertSame(array_sum(array_column($days, 'scheduledMinutes')), $r->json('totals.scheduledMinutes'));
        $this->assertSame(array_sum(array_column($days, 'creditedMinutes')), $r->json('totals.creditedMinutes'));
        $this->assertSame('Standard day', $r->json('today.shift.name'));
    }

    public function test_custom_range_and_validation(): void
    {
        $this->as('ali');
        $r = $this->getApi('/me/attendance?from='.$this->d(-2).'&to='.$this->d(-1))->assertOk();
        $this->assertCount(2, $r->json('days'));

        $bad = $this->assertApiError($this->getApi('/me/attendance?from='.$this->d(1).'&to='.$this->d(-1)), 400, 'VALIDATION_ERROR');
        $bad->assertJsonPath('fieldErrors.from', 'Start date must be on or before the end date.');
        $this->assertApiError($this->getApi('/me/attendance?from=yesterday'), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->getApi('/me/attendance?from=2020-01-01&to='.$this->today()), 400, 'VALIDATION_ERROR');
    }

    public function test_user_without_employee_record_has_no_own_attendance(): void
    {
        $this->assertApiError($this->as('nadia')->getApi('/me/attendance'), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'CHECK_IN']), 403, 'FORBIDDEN');
    }

    public function test_employee_cannot_read_a_colleagues_attendance(): void
    {
        // AC01: changing the id returns 404, never data.
        $this->assertApiError($this->as('fatima')->getApi('/attendance?employeeId='.$this->emp('ali')), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/attendance?employeeId=00000000-0000-0000-0000-000000000000'), 404, 'NOT_FOUND');

        $own = $this->getApi('/attendance')->assertOk();
        $this->assertSame([$this->emp('fatima')], array_column($own->json('rows'), 'employeeId'));
        $this->getApi('/attendance?employeeId='.$this->emp('fatima'))->assertOk()->assertJsonPath('employeeId', $this->emp('fatima'));
    }

    public function test_manager_scope_is_limited_to_managed_teams(): void
    {
        $this->as('hamza');
        $this->getApi('/attendance?employeeId='.$this->emp('ali'))->assertOk()->assertJsonStructure(['days', 'today', 'totals']);
        $this->assertApiError($this->getApi('/attendance?employeeId='.$this->emp('sana')), 404, 'NOT_FOUND');

        $rows = array_column($this->getApi('/attendance')->assertOk()->json('rows'), 'employeeId');
        foreach (['ali', 'fatima', 'zara', 'usman', 'hira', 'hamza'] as $visible) {
            $this->assertContains($this->emp($visible), $rows);
        }
        foreach (['sana', 'omar', 'ayesha', 'bilal'] as $hidden) {
            $this->assertNotContains($this->emp($hidden), $rows);
        }
        $this->assertNotContains($this->emp('kamran'), $rows); // suspended employees are not listed

        $video = array_column($this->getApi('/attendance?teamId='.$this->id('team-video'))->json('rows'), 'employeeId');
        sort($video);
        $expected = [$this->emp('usman'), $this->emp('hira')];
        sort($expected);
        $this->assertSame($expected, $video);
    }

    public function test_hr_and_auditor_see_the_organization_and_admin_sees_nothing(): void
    {
        $rows = $this->as('sana')->getApi('/attendance?from='.$this->d(-1).'&to='.$this->today())->assertOk();
        $this->assertCount(10, $rows->json('rows'));
        $rows->assertJsonStructure(['from', 'to', 'timezone', 'rows' => [['employeeId', 'days', 'totals']]]);
        $this->as('nadia')->getApi('/attendance?employeeId='.$this->emp('ali'))->assertOk();
        // The administrator role carries no attendance grant.
        $this->assertApiError($this->as('bilal')->getApi('/attendance?employeeId='.$this->emp('ali')), 404, 'NOT_FOUND');
    }

    /* ------------------------------------------------------------------ ported mock scenarios */

    public function test_seeded_missing_checkout_is_incomplete_provisional_and_auto_closed(): void
    {
        $day = $this->day('ali', $this->d(-3));
        if (in_array($day['status'], ['OFF', 'HOLIDAY'], true)) {
            $this->markTestSkipped('Three days ago was not a working day.');
        }
        $this->assertSame('INCOMPLETE', $day['status']);
        $this->assertTrue($day['provisional']);
        $this->assertArrayNotHasKey('checkOut', $day);
        $this->assertLessThanOrEqual($day['scheduledMinutes'], $day['creditedMinutes']);
        // Shift end + 2h is a provisional end with a review flag, not a full shift and not pay evidence.
        $this->assertSame(2 * 3600, strtotime($day['provisionalEnd']) - strtotime($day['scheduledEnd']));
        $this->assertNotEmpty(array_filter($day['flags'], fn ($f) => str_contains($f, 'auto-closed')));
        $this->assertContains('Correction pending', $day['flags']);
    }

    public function test_never_credits_more_than_eligible_scheduled_minutes(): void
    {
        $ids = array_map(fn ($p) => $this->emp($p), ['ali', 'fatima', 'usman', 'hira']);
        $all = $this->inOrg(fn () => $this->summaries()->computeRange($ids, $this->d(-14), $this->today()));
        $this->assertCount(4, $all);
        foreach ($all as $days) {
            $this->assertCount(15, $days);
            foreach ($days as $day) {
                $this->assertLessThanOrEqual($day['scheduledMinutes'], $day['creditedMinutes']);
                $this->assertGreaterThanOrEqual(0, $day['creditedMinutes']);
            }
        }
    }

    public function test_approved_full_day_leave_removes_the_day_from_eligibility(): void
    {
        $monday = $this->quietMonday();
        $wednesday = Tz::addDays($monday, 2);
        $this->travelToLocal($monday, '08:00');
        $id = $this->as('usman')->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $wednesday, 'endDate' => $wednesday, 'submit' => true])->assertOk()->json('id');
        $this->as('sana')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE'])->assertOk();
        $day = $this->day('usman', $wednesday);
        $this->assertContains('Approved leave', $day['flags']);
        $this->assertContains($day['status'], ['LEAVE', 'HOLIDAY']);
        $this->assertSame(0, $day['scheduledMinutes']);
        $this->assertSame(0, $day['creditedMinutes']);
    }

    public function test_seeded_late_arrival_is_late_and_grace_does_not_add_minutes(): void
    {
        $late = null;
        for ($i = -20; $i <= -1; $i++) {
            $day = $this->day('fatima', $this->d($i));
            if ($day['status'] === 'LATE') {
                $late = $day;
                break;
            }
        }
        $this->assertNotNull($late, 'Fatima has seeded late arrivals.');
        $lateBy = (int) round((strtotime($late['checkIn']) - strtotime($late['scheduledStart'])) / 60);
        $this->assertGreaterThan(10, $lateBy);
        $this->assertContains("Late by {$lateBy}m (grace 10m)", $late['flags']);
        // Presence starts at the real check-in: the late minutes are not credited back.
        $this->assertLessThanOrEqual($late['scheduledMinutes'] - $lateBy, $late['creditedMinutes']);
    }

    /* ------------------------------------------------------------------ AC04 */

    public function test_overnight_shift_belongs_to_its_start_date_and_is_not_cut_at_midnight(): void
    {
        $monday = $this->quietMonday();
        $friday = Tz::addDays($monday, 4);
        $saturday = Tz::addDays($monday, 5);
        // An employee assignment overrides the team's shift on the days it applies (Fridays).
        $this->inOrg(fn () => ShiftAssignment::query()->create([
            'shift_template_id' => $this->id('shift-night'), 'employee_id' => $this->emp('usman'), 'effective_from' => '2026-06-01',
        ]));

        $planned = $this->day('usman', $friday);
        $this->assertSame('Overnight render support', $planned['shiftName']);
        $this->assertSame($this->local($friday, '22:00'), $planned['scheduledStart']);
        $this->assertSame($this->local($saturday, '06:00'), $planned['scheduledEnd']);
        $this->assertSame(480, $planned['scheduledMinutes']);
        $this->assertSame('UNKNOWN', $planned['status']);
        $this->assertSame('Video late shift', $this->day('usman', Tz::addDays($monday, 3))['shiftName']); // Thursday: team shift

        $this->punch('usman', 'CHECK_IN', $friday, '22:03')->assertOk();
        $this->punch('usman', 'BREAK_START', $saturday, '01:00')->assertOk();
        $this->punch('usman', 'BREAK_END', $saturday, '01:20')->assertOk();
        $this->punch('usman', 'CHECK_OUT', $saturday, '06:05')->assertOk()->assertJsonPath('status', 'CHECKED_OUT');

        $this->travelToLocal($saturday, '09:00');
        $day = $this->day('usman', $friday);
        $this->assertSame('PRESENT', $day['status']);
        $this->assertFalse($day['provisional']);
        $this->assertSame($this->local($friday, '22:03'), $day['checkIn']);
        $this->assertSame($this->local($saturday, '06:05'), $day['checkOut']);
        $this->assertSame(20, $day['breakMinutes']);
        // 22:03 -> 06:00 is 477 minutes of presence; the 20-minute break is within the 30-minute paid allowance.
        $this->assertSame(477, $day['creditedMinutes']);

        // The tail after midnight stays on Friday; Saturday is simply off.
        $next = $this->day('usman', $saturday);
        $this->assertSame('OFF', $next['status']);
        $this->assertArrayNotHasKey('checkIn', $next);
        $this->assertSame([], $next['flags']);

        $row = $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('usman'))->whereDate('business_date', $friday)->first());
        $this->assertNotNull($row, 'Events materialize the business date of the overnight shift.');
        $this->assertSame(477, $row->credited_minutes);
    }

    public function test_holiday_overlap_makes_the_day_a_holiday_and_flags_work_on_it(): void
    {
        $monday = $this->quietMonday();
        $this->assertSame(480, $this->day('ali', $monday)['scheduledMinutes']);

        $this->as('sana')->postApi('/holidays', ['date' => $monday, 'name' => 'Founders day'])->assertOk()->assertJsonPath('date', $monday);
        $day = $this->day('ali', $monday);
        $this->assertSame('HOLIDAY', $day['status']);
        $this->assertSame(0, $day['scheduledMinutes']);
        $this->assertContains('Founders day', $day['flags']);

        $this->punch('ali', 'CHECK_IN', $monday, '10:00')->assertOk();
        $this->punch('ali', 'CHECK_OUT', $monday, '12:00')->assertOk();
        $worked = $this->day('ali', $monday);
        $this->assertSame('HOLIDAY', $worked['status']);
        $this->assertSame(0, $worked['creditedMinutes']);
        $this->assertContains('Worked on holiday', $worked['flags']);
    }

    public function test_approved_partial_leave_reduces_eligibility_without_marking_the_employee_late(): void
    {
        $monday = $this->quietMonday();
        $tuesday = Tz::addDays($monday, 1);
        $this->travelToLocal($monday, '08:00');
        $id = $this->as('ali')->postApi('/leave-requests', [
            'typeId' => $this->id('lt-annual'), 'startDate' => $tuesday, 'endDate' => $tuesday, 'partialMinutes' => 240, 'submit' => true,
        ])->assertOk()->assertJsonPath('requestedMinutes', 240)->json('id');
        $this->as('sana')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE'])->assertOk();

        $planned = $this->day('ali', $tuesday);
        $this->assertSame(240, $planned['scheduledMinutes']); // 480 scheduled paid - 240 approved excused
        $this->assertContains('Partial leave 240m', $planned['flags']);

        $this->punch('ali', 'CHECK_IN', $tuesday, '13:05')->assertOk();
        $this->punch('ali', 'CHECK_OUT', $tuesday, '18:00')->assertOk();
        $day = $this->day('ali', $tuesday);
        $this->assertSame('PRESENT', $day['status']);
        $this->assertSame(240, $day['scheduledMinutes']);
        $this->assertSame(240, $day['creditedMinutes']); // 295 minutes of presence, clipped at eligibility
    }

    public function test_missing_checkout_stays_in_progress_then_auto_closes_as_provisional(): void
    {
        $monday = $this->quietMonday();
        $this->punch('ali', 'CHECK_IN', $monday, '09:00')->assertOk()->assertJsonPath('status', 'WORKING');

        $this->travelToLocal($monday, '19:00'); // before shift end + 2h
        $open = $this->day('ali', $monday);
        $this->assertSame('PRESENT', $open['status']);
        $this->assertTrue($open['provisional']);
        $this->assertContains('In progress', $open['flags']);
        $this->assertArrayNotHasKey('provisionalEnd', $open);

        $this->travelToLocal(Tz::addDays($monday, 1), '10:00');
        $closed = $this->day('ali', $monday);
        $this->assertSame('INCOMPLETE', $closed['status']);
        $this->assertTrue($closed['provisional']);
        $this->assertArrayNotHasKey('checkOut', $closed);
        $this->assertSame($this->local($monday, '20:00'), $closed['provisionalEnd']);
        $this->assertSame(480, $closed['creditedMinutes']); // clipped at the schedule: the two extra hours are never credited
        $this->assertContains('Missing checkout — auto-closed at shift end + 2h (provisional, review required)', $closed['flags']);

        // The delay comes from the approved attendance policy.
        $this->inOrg(fn () => PolicyVersion::approved('ATTENDANCE')->forceFill(['config' => ['autoCloseHours' => 1, 'webCheckInAllowed' => true]])->save());
        $this->assertSame($this->local($monday, '19:00'), $this->day('ali', $monday)['provisionalEnd']);

        // The nightly command materializes the provisional day for the other domains.
        $this->travelToLocal(Tz::addDays($monday, 1), '00:30');
        $this->assertSame(0, Artisan::call('attendance:recompute'));
        $row = $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('ali'))->whereDate('business_date', $monday)->first());
        $this->assertSame('INCOMPLETE', $row->status);
        $this->assertTrue($row->provisional);
        $this->assertNotNull($row->provisional_end);
        $this->assertNull($row->check_out);
    }

    public function test_duplicate_break_start_and_invalid_sequences_are_rejected(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal($monday, '08:55');
        $this->as('ali');
        $this->getApi('/me/attendance')->assertJsonPath('today.status', 'NOT_CHECKED_IN')->assertJsonPath('today.nextActions', ['CHECK_IN']);

        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'CHECK_OUT']), 409, 'INVALID_TRANSITION'); // check-out before check-in
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'BREAK_START']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'LUNCH']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.kind', 'Unknown attendance event.');
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'CHECK_IN', 'employeeId' => $this->emp('fatima')]), 400, 'VALIDATION_ERROR');

        $in = $this->punch('ali', 'CHECK_IN', $monday, '09:00')->assertOk()->assertJsonPath('status', 'WORKING');
        $in->assertJsonPath('event.source', 'WEB')->assertJsonPath('event.kind', 'CHECK_IN')->assertJsonPath('event.flags', [])
            ->assertJsonPath('event.occurredAt', $this->local($monday, '09:00'))->assertJsonMissingPath('event.deviceId');
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'CHECK_IN']), 409, 'INVALID_TRANSITION'); // overlapping open interval
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'BREAK_END']), 409, 'INVALID_TRANSITION');

        $this->punch('ali', 'BREAK_START', $monday, '13:00')->assertOk()->assertJsonPath('status', 'ON_BREAK');
        $dup = $this->assertApiError($this->punch('ali', 'BREAK_START', $monday, '13:05'), 409, 'INVALID_TRANSITION');
        $dup->assertJsonPath('message', 'A break is already in progress.');
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'CHECK_OUT']), 409, 'INVALID_TRANSITION');
        $this->getApi('/me/attendance')->assertJsonPath('today.status', 'ON_BREAK')->assertJsonPath('today.nextActions', ['BREAK_END']);

        $this->punch('ali', 'BREAK_END', $monday, '14:00')->assertOk()->assertJsonPath('status', 'WORKING');
        $this->punch('ali', 'CHECK_OUT', $monday, '18:00')->assertOk()->assertJsonPath('status', 'CHECKED_OUT');

        $day = $this->day('ali', $monday);
        $this->assertSame('PRESENT', $day['status']);
        $this->assertSame(60, $day['breakMinutes']); // the rejected second start did not move the break
        $this->assertSame(480, $day['creditedMinutes']);
        $this->assertSame(480, $day['scheduledMinutes']);
        $this->assertFalse($day['provisional']);
        $this->assertSame(4, $this->inOrg(fn () => AttendanceEvent::query()->where('employee_id', $this->emp('ali'))
            ->where('occurred_at', '>=', Tz::zonedToUtc($monday, '00:00', self::TZ))->count()));
    }

    public function test_duplicate_break_start_in_the_event_stream_is_ignored_and_flagged(): void
    {
        // Evidence that arrives outside the web flow (e.g. a replayed agent batch) is reconciled, not double counted.
        $monday = $this->quietMonday();
        $this->travelToLocal(Tz::addDays($monday, 1), '08:00');
        $this->inOrg(function () use ($monday) {
            foreach ([['CHECK_IN', '09:00'], ['BREAK_START', '13:00'], ['BREAK_START', '13:10'], ['BREAK_END', '14:00'], ['CHECK_OUT', '18:00']] as [$kind, $at]) {
                $t = Tz::zonedToUtc($monday, $at, self::TZ);
                AttendanceEvent::query()->create(['employee_id' => $this->emp('fatima'), 'kind' => $kind, 'occurred_at' => $t, 'received_at' => $t, 'source' => 'AGENT', 'flags' => []]);
            }
        });
        $day = $this->day('fatima', $monday);
        $this->assertSame(60, $day['breakMinutes']);
        $this->assertSame(480, $day['creditedMinutes']);
        $this->assertContains('Duplicate break start ignored', $day['flags']);
    }

    public function test_same_idempotency_key_never_creates_a_second_event(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal($monday, '09:00');
        $count = fn () => $this->inOrg(fn () => AttendanceEvent::query()->where('employee_id', $this->emp('ali'))->where('kind', 'CHECK_IN')
            ->where('occurred_at', '>=', Tz::zonedToUtc($monday, '00:00', self::TZ))->count());

        $first = $this->as('ali')->postApi('/attendance/events', ['kind' => 'CHECK_IN'], ['Idempotency-Key' => 'punch-1'])->assertOk();
        $again = $this->postApi('/attendance/events', ['kind' => 'CHECK_IN'], ['Idempotency-Key' => 'punch-1'])->assertOk();
        $this->assertSame($first->json('event.id'), $again->json('event.id'));
        $this->assertSame(1, $count());

        // Even when the HTTP replay cache is gone, the event's own key keeps it single.
        $replayed = $this->inOrg(fn () => app(\App\Domain\Workforce\AttendanceClock::class)->record($this->emp('ali'), 'CHECK_IN', ['idempotencyKey' => 'punch-1']));
        $this->assertTrue($replayed['replayed']);
        $this->assertSame($first->json('event.id'), $replayed['event']->id);
        $this->assertSame(1, $count());

        // Without a key the same request is a real second attempt and the state machine rejects it.
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'CHECK_IN']), 409, 'INVALID_TRANSITION');
    }

    public function test_clock_skew_beyond_the_threshold_is_flagged_and_server_time_is_kept(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal($monday, '09:00');
        // The device clock was set back half an hour.
        $r = $this->as('ali')->postApi('/attendance/events', ['kind' => 'CHECK_IN', 'occurredAt' => $this->local($monday, '08:30')])->assertOk();
        $r->assertJsonPath('event.flags', ['CLOCK_SKEW'])
            ->assertJsonPath('event.occurredAt', $this->local($monday, '09:00'))
            ->assertJsonPath('event.receivedAt', $this->local($monday, '09:00'));

        $day = $this->day('ali', $monday);
        $this->assertContains('Clock skew detected', $day['flags']);
        $this->assertSame($this->local($monday, '09:00'), $day['checkIn']);
        $this->assertSame('PRESENT', $day['status']); // the interval is correct; the exception is visible

        // A small difference is not skew.
        $this->travelToLocal($monday, '13:00');
        $this->as('ali')->postApi('/attendance/events', ['kind' => 'BREAK_START', 'occurredAt' => $this->local($monday, '12:59')])
            ->assertOk()->assertJsonPath('event.flags', []);
        $this->assertApiError($this->postApi('/attendance/events', ['kind' => 'BREAK_END', 'occurredAt' => 'not-a-time']), 400, 'VALIDATION_ERROR');

        // Evidence received long after its event time is flagged when the day is computed.
        $this->inOrg(fn () => AttendanceEvent::query()->create([
            'employee_id' => $this->emp('fatima'), 'kind' => 'CHECK_IN', 'occurred_at' => Tz::zonedToUtc($monday, '09:00', self::TZ),
            'received_at' => Tz::zonedToUtc($monday, '09:20', self::TZ), 'source' => 'WEB', 'flags' => [],
        ]));
        $this->assertContains('Clock skew detected', $this->day('fatima', $monday)['flags']);
    }

    public function test_web_check_in_can_be_disabled_by_policy(): void
    {
        $this->inOrg(fn () => PolicyVersion::approved('ATTENDANCE')->forceFill(['config' => ['autoCloseHours' => 2, 'webCheckInAllowed' => false]])->save());
        $monday = $this->quietMonday();
        $this->assertApiError($this->punch('ali', 'CHECK_IN', $monday, '09:00'), 422, 'POLICY_BLOCKED');
    }

    public function test_attendance_events_are_append_only(): void
    {
        $event = $this->inOrg(fn () => AttendanceEvent::query()->where('employee_id', $this->emp('ali'))->firstOrFail());
        $this->expectException(\LogicException::class);
        $event->forceFill(['kind' => 'CHECK_OUT'])->save();
    }

    /* ------------------------------------------------------------------ contract with other domains */

    public function test_recording_events_materializes_the_daily_row(): void
    {
        $monday = $this->quietMonday();
        $row = fn () => $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('ali'))->whereDate('business_date', $monday)->first());
        $this->assertNull($row());

        $this->punch('ali', 'CHECK_IN', $monday, '09:25')->assertOk();
        $live = $row();
        $this->assertNotNull($live);
        $this->assertSame('LATE', $live->status);
        $this->assertTrue($live->provisional);
        $this->assertSame('Standard day', $live->shift_name);

        $this->punch('ali', 'CHECK_OUT', $monday, '18:00')->assertOk();
        $done = $row();
        $this->assertSame($live->id, $done->id); // upserted, one row per employee and day
        $this->assertFalse($done->provisional);
        $this->assertSame(480, $done->scheduled_minutes);
        $this->assertSame(455, $done->credited_minutes); // 09:25 -> 18:00 = 515 minus the 60-minute unpaid break
        $this->assertSame(1, $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('ali'))->whereDate('business_date', $monday)->count()));
    }

    public function test_summaries_contract_compute_recompute_and_range(): void
    {
        $date = $this->d(-2);
        $computed = $this->day('fatima', $date);
        $model = $this->inOrg(fn () => $this->summaries()->recompute($this->emp('fatima'), $date));
        $this->assertInstanceOf(DailyAttendance::class, $model);
        $this->assertEquals($computed, $model->toApi()); // same keys and values as the materialized row

        $written = $this->inOrg(fn () => $this->summaries()->recomputeRange([$this->emp('fatima'), $this->emp('ali')], $this->d(-4), $date));
        $this->assertSame(6, $written);
        $this->assertSame(0, $this->inOrg(fn () => $this->summaries()->recomputeRange([$this->emp('ali')], $date, $this->d(-4))));

        // The seeder materialized the last 45 days for every employee; recomputing never duplicates a day.
        $all = $this->inOrg(fn () => $this->summaries()->recomputeRange(null, $date, $date));
        $this->assertSame(12, $all);
        $this->assertSame(12, $this->inOrg(fn () => DailyAttendance::query()->whereDate('business_date', $date)->count()));
        $this->assertSame(1, $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('ali'))->where('business_date', $this->d(-30))->count()));
    }

    public function test_future_and_not_started_days_are_unknown_not_absent(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal($monday, '07:00');
        $today = $this->day('ali', $monday);
        $this->assertSame('UNKNOWN', $today['status']);
        $this->assertContains('Shift not started', $today['flags']);
        $this->assertContains('Future date', $this->day('ali', Tz::addDays($monday, 1))['flags']);

        $this->travelToLocal($monday, '11:00');
        $absent = $this->day('ali', $monday);
        $this->assertSame('ABSENT', $absent['status']);
        $this->assertTrue($absent['provisional']);

        $this->travelToLocal(Tz::addDays($monday, 2), '11:00');
        $past = $this->day('ali', $monday);
        $this->assertSame('ABSENT', $past['status']);
        $this->assertFalse($past['provisional']);
        $this->assertSame('OFF', $this->day('ali', Tz::addDays($monday, -1))['status']); // Sunday
        // A suspended employee is not expected to attend.
        $this->assertSame('OFF', $this->day('kamran', $monday)['status']);
    }
}
