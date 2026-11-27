<?php

namespace Tests\Feature\Workforce;

use App\Models\DailyAttendance;
use App\Models\Notification;
use App\Models\OvertimeRequest;
use App\Models\PolicyVersion;
use App\Support\Tz;

/** Overtime: request -> manager recommendation -> payroll validation (specification section 9). */
class OvertimeTest extends WorkforceTestCase
{
    public function test_lists_are_scoped(): void
    {
        $mine = $this->as('ali')->getApi('/overtime-requests?scope=mine')->assertOk();
        $this->assertEqualsCanonicalizing([$this->id('ot-1'), $this->id('ot-4')], array_column($mine->json(), 'id'));
        $first = collect($mine->json())->firstWhere('id', $this->id('ot-1'));
        $this->assertSame(['Ali Hassan', 'Primary logo refinement', false, false, '1.5', 'FULL_RATE'],
            [$first['employeeName'], $first['taskTitle'] ?? null, $first['canRecommend'], $first['canValidate'], $first['multiplier'], $first['rateBasis']]);
        $this->assertApiError($this->getApi('/overtime-requests?scope=team'), 403, 'FORBIDDEN');

        $team = collect($this->as('hamza')->getApi('/overtime-requests?scope=team')->assertOk()->json())->keyBy('id');
        $this->assertCount(4, $team);
        $this->assertTrue($team[$this->id('ot-4')]['canRecommend']);
        $this->assertTrue($team[$this->id('ot-2')]['canRecommend']); // flagged unscheduled overtime awaits a human
        $this->assertFalse($team[$this->id('ot-3')]['canRecommend']);
        $this->assertFalse($team[$this->id('ot-3')]['canValidate']);

        $payroll = collect($this->as('omar')->getApi('/overtime-requests?scope=team')->json())->keyBy('id');
        $this->assertTrue($payroll[$this->id('ot-3')]['canValidate']);
        $this->assertFalse($payroll[$this->id('ot-4')]['canValidate']);
    }

    public function test_request_validation_and_creation(): void
    {
        $this->as('ali');
        $bad = $this->assertApiError($this->postApi('/overtime-requests', ['date' => '', 'requestedMinutes' => 5, 'reason' => 'x', 'taskId' => $this->id('tsk-ep1')]), 400, 'VALIDATION_ERROR');
        $bad->assertJsonPath('fieldErrors.date', 'Choose the date.')->assertJsonPath('fieldErrors.requestedMinutes', 'Estimate between 15 and 720 minutes.')
            ->assertJsonPath('fieldErrors.reason', 'Explain why overtime is needed.')->assertJsonPath('fieldErrors.taskId', 'Choose one of your assigned tasks.');
        $this->assertApiError($this->postApi('/overtime-requests', ['date' => $this->d(1), 'requestedMinutes' => 60, 'reason' => 'Deadline', 'status' => 'PAYROLL_VALIDATED']), 400, 'VALIDATION_ERROR');

        $ok = $this->postApi('/overtime-requests', ['date' => $this->d(1), 'taskId' => '', 'requestedMinutes' => 90, 'reason' => 'Print deadline tomorrow'])->assertOk();
        $ok->assertJsonPath('status', 'PENDING')->assertJsonPath('unscheduled', false)->assertJsonPath('requestedMinutes', 90)->assertJsonPath('employeeName', 'Ali Hassan')
            ->assertJsonMissingPath('approvalToWork')->assertJsonMissingPath('approvedMinutes')->assertJsonMissingPath('actualMinutes');
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('hamza'))->where('title', 'Overtime request')->exists());

        // Asked after the day: worked without prior approval, so it is flagged for review (never auto-rejected).
        $this->postApi('/overtime-requests', ['date' => $this->d(-1), 'taskId' => $this->id('tsk-guidelines'), 'requestedMinutes' => 60, 'reason' => 'Stayed late for exports'])->assertOk()
            ->assertJsonPath('status', 'FLAGGED')->assertJsonPath('unscheduled', true)->assertJsonPath('taskTitle', fn ($t) => is_string($t) && $t !== '');
        $this->assertApiError($this->as('nadia')->postApi('/overtime-requests', ['date' => $this->d(1), 'requestedMinutes' => 60, 'reason' => 'Deadline']), 403, 'FORBIDDEN');
    }

    public function test_manager_recommends_then_payroll_validates_payable_minutes(): void
    {
        $pending = $this->id('ot-4');   // Ali, in two days
        $recommended = $this->id('ot-3'); // Fatima, recommended, 90 verified minutes

        // Approval to work: only the employee's manager.
        $this->assertApiError($this->as('ali')->postApi("/overtime-requests/$pending/decision", ['action' => 'RECOMMEND']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('fatima')->postApi("/overtime-requests/$pending/decision", ['action' => 'RECOMMEND']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('omar')->postApi("/overtime-requests/$pending/decision", ['action' => 'RECOMMEND']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi("/overtime-requests/$pending/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 60, 'rateBasis' => 'FULL_RATE']), 409, 'INVALID_TRANSITION');
        $this->as('hamza')->postApi("/overtime-requests/$pending/decision", ['action' => 'RECOMMEND', 'approvalToWork' => true])->assertOk()
            ->assertJsonPath('status', 'MANAGER_RECOMMENDED')->assertJsonPath('approvalToWork', true)->assertJsonMissingPath('approvedMinutes')->assertJsonPath('canRecommend', false);
        $this->assertApiError($this->postApi("/overtime-requests/$pending/decision", ['action' => 'RECOMMEND']), 409, 'INVALID_TRANSITION');
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('omar'))->where('title', 'Overtime to validate')->exists());

        // Payable minutes cannot be validated before the overtime was worked and verified.
        $this->assertApiError($this->as('omar')->postApi("/overtime-requests/$pending/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 60, 'rateBasis' => 'FULL_RATE']), 422, 'POLICY_BLOCKED');

        // Approval of payable minutes: only payroll, capped at verified actual minutes, policy multiplier.
        $this->assertApiError($this->as('hamza')->postApi("/overtime-requests/$recommended/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 60, 'rateBasis' => 'FULL_RATE']), 403, 'FORBIDDEN');
        $this->as('omar');
        $this->assertApiError($this->postApi("/overtime-requests/$recommended/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 91]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.approvedMinutes', "Approved minutes can't exceed verified actual minutes (90).")
            ->assertJsonPath('fieldErrors.rateBasis', 'Choose whether the amount is full rate or premium only.');
        $this->assertApiError($this->postApi("/overtime-requests/$recommended/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 80, 'rateBasis' => 'FULL_RATE', 'multiplier' => '2.0']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.multiplier', 'The multiplier is set by the approved overtime policy (1.5).');

        $ok = $this->postApi("/overtime-requests/$recommended/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 80, 'rateBasis' => 'PREMIUM_ONLY', 'multiplier' => '1.5'])->assertOk();
        $ok->assertJsonPath('status', 'PAYROLL_VALIDATED')->assertJsonPath('approvedMinutes', 80)->assertJsonPath('actualMinutes', 90)->assertJsonPath('rateBasis', 'PREMIUM_ONLY')
            ->assertJsonPath('multiplier', '1.5')->assertJsonPath('approvalToWork', true)->assertJsonPath('canValidate', false)->assertJsonPath('policyVersion', 1);
        $this->assertApiError($this->postApi("/overtime-requests/$recommended/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 80, 'rateBasis' => 'FULL_RATE']), 409, 'INVALID_TRANSITION');

        // Approved overtime is kept separately on the day, not mixed into credited presence.
        $date = $this->inOrg(fn () => OvertimeRequest::query()->findOrFail($recommended)->date->toDateString());
        $day = $this->day('fatima', $date);
        $this->assertSame(80, $day['overtimeMinutes']);
        $this->assertLessThanOrEqual($day['scheduledMinutes'], $day['creditedMinutes']);
        $this->assertSame(80, $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('fatima'))->whereDate('business_date', $date)->value('overtime_minutes')));
    }

    public function test_multiplier_comes_only_from_an_approved_policy(): void
    {
        $this->inOrg(fn () => PolicyVersion::query()->where('type', 'OVERTIME')->update(['status' => 'DRAFT']));
        $r = $this->assertApiError($this->as('omar')->postApi('/overtime-requests/'.$this->id('ot-3').'/decision', ['action' => 'VALIDATE', 'approvedMinutes' => 60, 'rateBasis' => 'FULL_RATE', 'multiplier' => '1.5']), 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('No approved overtime policy', $r->json('message'));
    }

    public function test_reject_needs_a_reason_and_a_reviewer(): void
    {
        $flagged = $this->id('ot-2');
        $this->assertApiError($this->as('usman')->postApi("/overtime-requests/$flagged/decision", ['action' => 'REJECT', 'reason' => 'no']), 403, 'FORBIDDEN');
        $this->as('hamza');
        $this->assertApiError($this->postApi("/overtime-requests/$flagged/decision", ['action' => 'REJECT']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi("/overtime-requests/$flagged/decision", ['action' => 'ESCALATE']), 400, 'VALIDATION_ERROR');
        $this->postApi("/overtime-requests/$flagged/decision", ['action' => 'REJECT', 'reason' => 'Render could have waited'])->assertOk()
            ->assertJsonPath('status', 'REJECTED')->assertJsonPath('decisionReason', 'Render could have waited')->assertJsonPath('actualMinutes', 95);
        $this->assertApiError($this->postApi("/overtime-requests/$flagged/decision", ['action' => 'RECOMMEND']), 409, 'INVALID_TRANSITION');
        // Payroll rejects only what the manager recommended.
        $this->assertApiError($this->as('omar')->postApi('/overtime-requests/'.$this->id('ot-4').'/decision', ['action' => 'REJECT', 'reason' => 'Not yet']), 409, 'INVALID_TRANSITION');
        $this->postApi('/overtime-requests/'.$this->id('ot-3').'/decision', ['action' => 'REJECT', 'reason' => 'Not supported by attendance'])->assertOk()->assertJsonPath('status', 'REJECTED');
    }

    public function test_unscheduled_overtime_from_attendance_is_flagged_and_split_across_midnight(): void
    {
        $monday = $this->quietMonday();
        $tuesday = Tz::addDays($monday, 1);
        $this->punch('ali', 'CHECK_IN', $monday, '09:00')->assertOk();
        $this->punch('ali', 'BREAK_START', $monday, '13:00')->assertOk();
        $this->punch('ali', 'BREAK_END', $monday, '14:00')->assertOk();
        $requests = fn () => $this->inOrg(fn () => OvertimeRequest::query()->where('employee_id', $this->emp('ali'))->whereDate('date', $monday)->get());
        $this->assertCount(0, $requests()); // nothing is assumed while the day is in progress

        $this->punch('ali', 'CHECK_OUT', $tuesday, '01:30')->assertOk();
        $found = $requests();
        $this->assertCount(1, $found);
        $ot = $found[0];
        $this->assertSame(['FLAGGED', true, 0, 450], [$ot->status, $ot->unscheduled, $ot->requested_minutes, $ot->actual_minutes]); // 18:00 -> 01:30
        $this->assertNull($ot->approved_minutes);
        $this->assertNull($ot->approval_to_work);
        $this->assertSame('ATTENDANCE', $ot->evidence['source']);
        $this->assertSame([[$monday, 360], [$tuesday, 90]], array_map(fn ($s) => [$s['date'], $s['minutes']], $ot->evidence['segments']));
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('hamza'))->where('title', 'Unscheduled overtime to review')->exists());

        // Credited presence stays clipped at the schedule and the day belongs to Monday.
        $day = $this->day('ali', $monday);
        $this->assertSame([480, 480, 0], [$day['scheduledMinutes'], $day['creditedMinutes'], $day['overtimeMinutes']]);
        $this->assertSame($this->local($tuesday, '01:30'), $day['checkOut']);

        // Recomputing again never creates a second request.
        $this->inOrg(fn () => app(\App\Domain\Workforce\Overtime::class)->syncEvidence([$this->emp('ali')], $monday, $tuesday));
        $this->assertCount(1, $requests());

        // The manager recommends, payroll validates no more than the verified minutes.
        $this->as('hamza')->postApi("/overtime-requests/{$ot->id}/decision", ['action' => 'RECOMMEND', 'approvalToWork' => false])->assertOk()->assertJsonPath('approvalToWork', false);
        $this->assertApiError($this->as('omar')->postApi("/overtime-requests/{$ot->id}/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 451, 'rateBasis' => 'FULL_RATE']), 400, 'VALIDATION_ERROR');
        $this->postApi("/overtime-requests/{$ot->id}/decision", ['action' => 'VALIDATE', 'approvedMinutes' => 450, 'rateBasis' => 'FULL_RATE'])->assertOk()->assertJsonPath('multiplier', '1.5');
        $this->assertSame(450, $this->day('ali', $monday)['overtimeMinutes']);
    }
}
