<?php

namespace Tests\Feature\Workforce;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceEvent;
use App\Models\Notification;
use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;

/** Correction workflow: employee proposes -> manager validates -> HR approves/rejects (section 8, AC04). */
class CorrectionTest extends WorkforceTestCase
{
    public function test_lists_are_scoped_to_own_and_reviewable_corrections(): void
    {
        $mine = $this->as('ali')->getApi('/attendance/corrections?scope=mine')->assertOk();
        $this->assertSame([$this->id('cor-1')], array_column($mine->json(), 'id'));
        $mine->assertJsonPath('0.employeeName', 'Ali Hassan')->assertJsonPath('0.canValidate', false)->assertJsonPath('0.canApprove', false)
            ->assertJsonPath('0.status', 'PROPOSED')->assertJsonPath('0.affectsLockedPayroll', false);
        $this->assertApiError($this->getApi('/attendance/corrections?scope=team'), 403, 'FORBIDDEN');

        $team = collect($this->as('hamza')->getApi('/attendance/corrections?scope=team')->assertOk()->json())->keyBy('id');
        $this->assertTrue($team[$this->id('cor-1')]['canValidate']);
        $this->assertFalse($team[$this->id('cor-1')]['canApprove']);
        $this->assertFalse($team[$this->id('cor-2')]['canValidate']);

        $hr = collect($this->as('sana')->getApi('/attendance/corrections?scope=team')->assertOk()->json())->keyBy('id');
        $this->assertTrue($hr[$this->id('cor-2')]['canApprove']);
        $this->assertFalse($hr[$this->id('cor-1')]['canApprove']);
        $this->assertApiError($this->as('omar')->getApi('/attendance/corrections?scope=team'), 403, 'FORBIDDEN');
    }

    public function test_propose_validates_input_and_notifies_the_manager(): void
    {
        $date = $this->d(-1);
        $this->as('fatima');
        $bad = $this->assertApiError($this->postApi('/attendance/corrections', ['businessDate' => $this->d(1), 'reason' => 'short']), 400, 'VALIDATION_ERROR');
        $bad->assertJsonPath('fieldErrors.businessDate', "You can't correct a future day.")
            ->assertJsonPath('fieldErrors.proposedCheckIn', 'Propose a corrected check-in and/or check-out time.')
            ->assertJsonPath('fieldErrors.reason', 'Explain the correction (at least 10 characters).');
        $this->assertApiError($this->postApi('/attendance/corrections', [
            'businessDate' => $date, 'proposedCheckIn' => $this->local($date, '18:00'), 'proposedCheckOut' => $this->local($date, '09:00'), 'reason' => 'Swapped the two times by mistake',
        ]), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.proposedCheckOut', 'Check-out must be after check-in.');
        $this->assertApiError($this->postApi('/attendance/corrections', [
            'businessDate' => $date, 'proposedCheckIn' => $this->local($this->d(-9), '09:00'), 'reason' => 'A time from a different week',
        ]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/attendance/corrections', ['businessDate' => $date, 'proposedCheckIn' => $this->local($date, '09:00'), 'reason' => 'Valid reason here', 'status' => 'APPROVED']), 400, 'VALIDATION_ERROR');

        $ok = $this->postApi('/attendance/corrections', ['businessDate' => $date, 'proposedCheckIn' => $this->local($date, '09:01'), 'reason' => 'Badge reader was offline at the door'])->assertOk();
        $ok->assertJsonPath('status', 'PROPOSED')->assertJsonPath('businessDate', $date)->assertJsonPath('proposedCheckIn', $this->local($date, '09:01'))
            ->assertJsonPath('employeeName', 'Fatima Noor')->assertJsonPath('canValidate', false)->assertJsonPath('affectsLockedPayroll', false);
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('hamza'))->where('title', 'Correction to validate')->where('body', 'like', '%Fatima Noor%'.$date.'%')->exists());

        $dup = $this->assertApiError($this->postApi('/attendance/corrections', ['businessDate' => $date, 'proposedCheckOut' => $this->local($date, '18:30'), 'reason' => 'Second attempt for the same day']), 400, 'VALIDATION_ERROR');
        $dup->assertJsonPath('fieldErrors.businessDate', 'A correction for this day is already pending.');
        $this->assertApiError($this->as('nadia')->postApi('/attendance/corrections', ['businessDate' => $date, 'reason' => 'x']), 403, 'FORBIDDEN');
    }

    public function test_full_workflow_appends_correction_events_and_recomputes_the_day(): void
    {
        $id = $this->id('cor-1');
        $correction = $this->inOrg(fn () => AttendanceCorrection::query()->findOrFail($id));
        $date = $correction->business_date->toDateString();
        $before = $this->day('ali', $date);
        $originals = $this->inOrg(fn () => AttendanceEvent::query()->where('employee_id', $this->emp('ali'))->whereNull('correction_id')->orderBy('id')->get()->map->getAttributes()->all());

        // Nobody decides their own correction; colleagues cannot even see it; HR cannot skip the manager.
        $this->assertApiError($this->as('ali')->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('fatima')->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('sana')->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE']), 409, 'INVALID_TRANSITION')
            ->assertJsonPath('message', 'A manager must validate before HR approval.');
        $this->assertApiError($this->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE']), 403, 'FORBIDDEN'); // HR has no manager capability
        $this->assertApiError($this->postApi("/attendance/corrections/$id/decision", ['decision' => 'MAYBE']), 400, 'VALIDATION_ERROR');

        $this->as('hamza')->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE'])->assertOk()
            ->assertJsonPath('status', 'MANAGER_VALIDATED')->assertJsonPath('managerDecisionBy', $this->emp('hamza'))->assertJsonPath('canValidate', false);
        // Only HR approves: the manager cannot, and validating twice is an invalid transition.
        $this->assertApiError($this->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->as('omar')->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');

        $approved = $this->as('sana')->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE'])->assertOk();
        $approved->assertJsonPath('status', 'APPROVED')->assertJsonPath('hrDecisionBy', $this->emp('sana'))->assertJsonPath('revision', 2)
            ->assertJsonPath('affectsLockedPayroll', false)->assertJsonPath('canApprove', false);
        $this->assertApiError($this->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE']), 409, 'INVALID_TRANSITION');

        // Originals are untouched; a CORRECTION-sourced check-out linked to the correction was appended.
        $this->assertSame($originals, $this->inOrg(fn () => AttendanceEvent::query()->where('employee_id', $this->emp('ali'))->whereNull('correction_id')->orderBy('id')->get()->map->getAttributes()->all()));
        $linked = $this->inOrg(fn () => AttendanceEvent::query()->where('correction_id', $id)->get());
        $this->assertCount(1, $linked);
        $this->assertSame(['CHECK_OUT', 'CORRECTION'], [$linked[0]->kind, $linked[0]->source]);
        $this->assertTrue($linked[0]->occurred_at->equalTo($correction->proposed_check_out));

        $after = $this->day('ali', $date);
        $this->assertContains('Corrected (approved revision)', $after['flags']);
        $this->assertNotContains('Correction pending', $after['flags']);
        if (! in_array($before['status'], ['OFF', 'HOLIDAY'], true)) {
            $this->assertSame('INCOMPLETE', $before['status']);
            $this->assertContains($after['status'], ['PRESENT', 'LATE']);
            $this->assertFalse($after['provisional']);
            $this->assertArrayNotHasKey('provisionalEnd', $after);
            $this->assertSame(strtotime($correction->proposed_check_out->toIso8601String()), strtotime($after['checkOut']));
        }
        $row = $this->inOrg(fn () => \App\Models\DailyAttendance::query()->where('employee_id', $this->emp('ali'))->whereDate('business_date', $date)->firstOrFail());
        $this->assertSame($after['status'], $row->status);
        $this->assertSame([$id], $row->source_revision_ids);
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('ali'))->where('title', 'Attendance correction approved')->exists());
        $this->assertDatabaseHas('audit_events', ['action' => 'attendance.correction.approve', 'target_id' => $id, 'actor_id' => $this->usr('sana')]);
    }

    public function test_reject_needs_a_reason_and_the_right_stage(): void
    {
        $proposed = $this->id('cor-1');
        $validated = $this->id('cor-2');
        $this->as('sana');
        $this->assertApiError($this->postApi("/attendance/corrections/$validated/decision", ['decision' => 'REJECT']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Give a reason for rejecting.');
        $this->assertApiError($this->postApi("/attendance/corrections/$proposed/decision", ['decision' => 'REJECT', 'reason' => 'Not at this stage']), 409, 'INVALID_TRANSITION');
        $this->postApi("/attendance/corrections/$validated/decision", ['decision' => 'REJECT', 'reason' => 'Door log shows 09:22'])->assertOk()
            ->assertJsonPath('status', 'REJECTED')->assertJsonPath('decisionReason', 'Door log shows 09:22')->assertJsonPath('hrDecisionBy', $this->emp('sana'));
        $this->assertSame(0, $this->inOrg(fn () => AttendanceEvent::query()->where('correction_id', $validated)->count()));

        $this->as('hamza')->postApi("/attendance/corrections/$proposed/decision", ['decision' => 'REJECT', 'reason' => 'No work log that evening'])->assertOk()
            ->assertJsonPath('status', 'REJECTED')->assertJsonPath('managerDecisionBy', $this->emp('hamza'));
        $this->assertApiError($this->as('ali')->postApi('/attendance/corrections/00000000-0000-0000-0000-000000000000/decision', ['decision' => 'VALIDATE']), 404, 'NOT_FOUND');
    }

    public function test_manager_cannot_validate_outside_their_teams_and_hr_cannot_approve_their_own(): void
    {
        $date = $this->d(-1);
        $own = $this->as('sana')->postApi('/attendance/corrections', ['businessDate' => $date, 'proposedCheckOut' => $this->local($date, '18:20'), 'reason' => 'Forgot to check out after the review'])->assertOk()->json('id');
        // Sana is in Operations, which Hamza does not manage.
        $this->assertApiError($this->as('hamza')->postApi("/attendance/corrections/$own/decision", ['decision' => 'VALIDATE']), 404, 'NOT_FOUND');
        $this->inOrg(fn () => AttendanceCorrection::query()->whereKey($own)->update(['status' => 'MANAGER_VALIDATED']));
        $this->assertApiError($this->as('sana')->postApi("/attendance/corrections/$own/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        // The owner also holds the approval grant and is another approver.
        $this->as('ayesha')->postApi("/attendance/corrections/$own/decision", ['decision' => 'APPROVE'])->assertOk()->assertJsonPath('status', 'APPROVED');
    }

    public function test_correction_after_payroll_lock_proposes_an_adjustment_and_never_rewrites_the_payslip(): void
    {
        // AC04: the period two months ago is PAID; the following period has an open run under review.
        [$paid, $date] = $this->inOrg(function () {
            $period = PayrollPeriod::query()->findOrFail($this->id('pp-2'));
            $date = $period->start_date->toDateString();
            while (! in_array(Tz::weekday($date), [1, 2, 3, 4, 5], true)) {
                $date = Tz::addDays($date, 1);
            }

            return [$period, $date];
        });
        $ali = $this->emp('ali');
        $snapshot = fn () => $this->inOrg(fn () => [
            DB::table('payslips')->where('run_id', $this->id('run-2'))->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('payroll_lines')->where('run_id', $this->id('run-2'))->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('pay_components')->whereIn('line_id', PayrollLine::query()->where('run_id', $this->id('run-2'))->pluck('id'))->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('payroll_runs')->where('id', $this->id('run-2'))->get()->map(fn ($r) => (array) $r)->all(),
        ]);
        $paidBefore = $snapshot();
        $this->assertNotEmpty($paidBefore[0]);

        $id = $this->as('ali')->postApi('/attendance/corrections', [
            'businessDate' => $date, 'proposedCheckIn' => $this->local($date, '09:00'), 'proposedCheckOut' => $this->local($date, '18:00'),
            'reason' => 'Attendance was never recorded on this day',
        ])->assertOk()->assertJsonPath('affectsLockedPayroll', true)->json('id');
        $this->as('hamza')->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE'])->assertOk();
        $this->as('sana')->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE'])->assertOk()
            ->assertJsonPath('status', 'APPROVED')->assertJsonPath('affectsLockedPayroll', true);

        // The daily summary is a new revision...
        $day = $this->day('ali', $date);
        $this->assertSame('PRESENT', $day['status']);
        $this->assertSame(480, $day['creditedMinutes']);
        // ...but nothing that was paid changed.
        $this->assertEquals($paidBefore, $snapshot());
        $this->assertSame(1, $this->inOrg(fn () => Payslip::query()->where('run_id', $this->id('run-2'))->where('employee_id', $ali)->count()));

        // A PROPOSED adjustment sits on Ali's line of the next open run, linked to the original component.
        $line = $this->inOrg(fn () => PayrollLine::query()->where('run_id', $this->id('run-1'))->where('employee_id', $ali)->firstOrFail());
        $component = $this->inOrg(fn () => PayComponent::query()->where('line_id', $line->id)->where('category', 'ADJUSTMENT')->first());
        $this->assertNotNull($component);
        $this->assertSame('PROPOSED', $component->status);
        $this->assertNull($component->approved_by);
        $this->assertSame($this->emp('sana'), $component->proposed_by);
        $this->assertSame($this->id('run-2-emp-ali-c0'), $component->correction_of);
        $this->assertStringContainsString($date, $component->description);
        $this->assertStringContainsString($id, $component->evidence);
        $this->assertSame('+480 min', $component->quantity);

        $this->assertTrue(Notification::query()->where('user_id', $this->usr('omar'))->where('title', 'Correction affects locked payroll')->exists());
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('ali'))->where('body', 'like', '%payroll period is locked%')->exists());
        $this->assertSame($paid->id, $this->id('pp-2'));
    }

    public function test_locked_period_without_a_later_open_run_is_only_flagged(): void
    {
        $date = $this->inOrg(function () {
            $date = PayrollPeriod::query()->findOrFail($this->id('pp-2'))->start_date->toDateString();
            while (! in_array(Tz::weekday($date), [1, 2, 3, 4, 5], true)) {
                $date = Tz::addDays($date, 1);
            }
            // The only later run is no longer open.
            DB::table('payroll_runs')->where('id', $this->id('run-1'))->update(['state' => 'LOCKED']);

            return $date;
        });
        $components = fn () => $this->inOrg(fn () => PayComponent::query()->count());
        $before = $components();
        $id = $this->as('fatima')->postApi('/attendance/corrections', ['businessDate' => $date, 'proposedCheckIn' => $this->local($date, '09:00'), 'proposedCheckOut' => $this->local($date, '17:00'), 'reason' => 'Attendance was never recorded on this day'])->json('id');
        $this->as('hamza')->postApi("/attendance/corrections/$id/decision", ['decision' => 'VALIDATE'])->assertOk();
        $this->as('sana')->postApi("/attendance/corrections/$id/decision", ['decision' => 'APPROVE'])->assertOk()->assertJsonPath('affectsLockedPayroll', true);
        $this->assertSame($before, $components());
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('omar'))->where('body', 'like', '%No open later run%')->exists());
    }
}
