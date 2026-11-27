<?php

namespace Tests\Feature\Work;

use App\Models\AuditEvent;
use App\Models\DailyAttendance;
use App\Models\WorkLog;
use App\Support\Tz;
use Database\Seeders\Demo;
use Tests\TestCase;

/** Work logs: entry, overlap and daily reconciliation, listing and review (sections 12 and 21). */
class WorkLogTest extends TestCase
{
    use WorkHelpers;

    private function day(int $offset): string
    {
        return Tz::addDays(Tz::today('Asia/Karachi'), $offset);
    }

    private function noAttendance(string $persona, string $date): void
    {
        DailyAttendance::query()->withoutGlobalScopes()->where('employee_id', $this->emp($persona))->whereDate('business_date', $date)->delete();
    }

    private function attendance(string $persona, string $date, int $credited, array $overrides = []): void
    {
        $this->noAttendance($persona, $date);
        DailyAttendance::query()->create(array_merge([
            'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'business_date' => $date, 'status' => 'PRESENT',
            'check_in' => Tz::zonedToUtc($date, '09:00', 'Asia/Karachi'), 'check_out' => Tz::zonedToUtc($date, '18:00', 'Asia/Karachi'),
            'scheduled_minutes' => 480, 'credited_minutes' => $credited, 'provisional' => false,
        ], $overrides));
    }

    private function log(string $taskKey, array $body)
    {
        return $this->postApi('/tasks/'.$this->id($taskKey).'/work-logs', $body);
    }

    public function test_assignee_logs_work_and_input_is_validated(): void
    {
        $date = $this->day(-20);
        $this->noAttendance('ali', $date);
        $this->as('ali');
        $created = $this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 90, 'description' => 'Typography chapter', 'source' => 'MANUAL'])->assertCreated();
        $created->assertJsonPath('employeeId', $this->emp('ali'))->assertJsonPath('taskId', $this->id('tsk-guidelines'))->assertJsonPath('businessDate', $date)
            ->assertJsonPath('durationMinutes', 90)->assertJsonPath('status', 'SUBMITTED')->assertJsonPath('source', 'MANUAL')->assertJsonMissingPath('approvedMinutes');

        $bad = $this->log('tsk-guidelines', ['businessDate' => $this->day(1), 'durationMinutes' => 3, 'description' => 'abc', 'source' => 'NAP']);
        $this->assertSame([
            'source' => 'Choose a valid source.',
            'businessDate' => "Work can't be logged for a future date.",
            'durationMinutes' => 'Enter between 5 and 720 minutes.',
            'description' => 'Describe the work (at least 5 characters).',
        ], $this->assertApiError($bad, 400, 'VALIDATION_ERROR')->json('fieldErrors'));
        $this->assertApiError($this->log('tsk-guidelines', ['businessDate' => '2026-02-31', 'durationMinutes' => 30, 'description' => 'Impossible date']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.businessDate', 'Choose a date.');
        $this->assertApiError($this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 30, 'description' => 'Extra key', 'status' => 'APPROVED']), 400, 'VALIDATION_ERROR');

        // Only the assignee logs work, and not on closed tasks.
        $this->assertApiError($this->log('tsk-cat-cover', ['businessDate' => $date, 'durationMinutes' => 30, 'description' => 'After closure']), 403, 'FORBIDDEN');
        $body = ['businessDate' => $date, 'durationMinutes' => 30, 'description' => 'Not my task'];
        $this->assertApiError($this->as('hamza')->log('tsk-guidelines', $body), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('zara')->log('tsk-guidelines', $body), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('fatima')->log('tsk-guidelines', $body), 404, 'NOT_FOUND');
    }

    public function test_without_attendance_the_twelve_hour_daily_cap_applies(): void
    {
        $date = $this->day(-21);
        $this->noAttendance('ali', $date);
        $this->as('ali');
        $this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 700, 'description' => 'Long production day'])->assertCreated();
        $over = $this->log('tsk-home', ['businessDate' => $date, 'durationMinutes' => 30, 'description' => 'One more thing']);
        $this->assertApiError($over, 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.durationMinutes', "This would bring $date to 730 minutes, above the 12-hour daily cap. Logs must reconcile to attendance.");
        $this->log('tsk-home', ['businessDate' => $date, 'durationMinutes' => 20, 'description' => 'Exactly at the cap'])->assertCreated();
    }

    public function test_daily_total_is_capped_against_attendance_plus_approved_non_tracked_work(): void
    {
        $date = $this->day(-22);
        $this->attendance('ali', $date, 300);
        $this->as('ali');
        $this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 200, 'description' => 'Layout work'])->assertCreated();
        $over = $this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 150, 'description' => 'More layout work']);
        $this->assertApiError($over, 400, 'VALIDATION_ERROR');
        $this->assertStringContainsString('350 logged minutes, above the 300 minutes available from attendance plus approved non-tracked work', $over->json('fieldErrors.durationMinutes'));

        // Meetings and offline work are not bounded by attendance: they count once a reviewer approved them.
        $meeting = $this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 60, 'description' => 'Client review call', 'source' => 'MEETING'])->assertCreated();
        $this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 100, 'description' => 'Fill the remaining attendance'])->assertCreated();
        $this->assertApiError($this->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 5, 'description' => 'Over attendance']), 400, 'VALIDATION_ERROR');
        $this->as('hamza')->postApi('/worklogs/'.$meeting->json('id').'/decision', ['decision' => 'APPROVE'])->assertOk();
        // Approval of non-tracked work does not free tracked minutes beyond the attendance.
        $this->assertApiError($this->as('ali')->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 5, 'description' => 'Still over attendance']), 400, 'VALIDATION_ERROR');
        // A rejected log no longer counts.
        $tracked = WorkLog::query()->where('employee_id', $this->emp('ali'))->whereDate('business_date', $date)->where('duration_minutes', 100)->firstOrFail();
        $this->as('hamza')->postApi("/worklogs/{$tracked->id}/decision", ['decision' => 'REJECT', 'reason' => 'Duplicate entry'])->assertOk();
        $this->as('ali')->log('tsk-guidelines', ['businessDate' => $date, 'durationMinutes' => 100, 'description' => 'Re-entered correctly'])->assertCreated();

        // A day that is still open (no check-out) or only provisional cannot bound the logs yet.
        $open = $this->day(-23);
        $this->attendance('ali', $open, 0, ['check_out' => null, 'status' => 'INCOMPLETE']);
        $this->log('tsk-guidelines', ['businessDate' => $open, 'durationMinutes' => 240, 'description' => 'Missing check-out day'])->assertCreated();
        // An absent day has no attendance to log against.
        $absent = $this->day(-24);
        $this->attendance('ali', $absent, 0, ['check_in' => null, 'check_out' => null, 'status' => 'ABSENT']);
        $this->assertApiError($this->log('tsk-guidelines', ['businessDate' => $absent, 'durationMinutes' => 30, 'description' => 'Worked while absent']), 400, 'VALIDATION_ERROR');
        $this->log('tsk-guidelines', ['businessDate' => $absent, 'durationMinutes' => 30, 'description' => 'Worked offline at the printer', 'source' => 'OFFLINE_WORK'])->assertCreated();
    }

    public function test_overlapping_explicit_intervals_are_rejected(): void
    {
        $date = $this->day(-25);
        $this->noAttendance('ali', $date);
        $at = fn (string $hhmm) => \App\Support\Api::ts(Tz::zonedToUtc($date, $hhmm, 'Asia/Karachi'));
        $this->as('ali');

        $first = $this->log('tsk-guidelines', ['startAt' => $at('09:00'), 'endAt' => $at('11:00'), 'description' => 'Morning block'])->assertCreated();
        $first->assertJsonPath('durationMinutes', 120)->assertJsonPath('businessDate', $date)->assertJsonPath('startAt', $at('09:00'))->assertJsonPath('endAt', $at('11:00'));

        $clash = $this->log('tsk-home', ['businessDate' => $date, 'startAt' => $at('10:30'), 'endAt' => $at('12:00'), 'description' => 'Overlapping block']);
        $this->assertApiError($clash, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.startAt', 'This overlaps another work log (09:00–11:00).');
        // Touching intervals do not overlap; the duration may be shorter than the interval, not longer.
        $this->log('tsk-home', ['businessDate' => $date, 'startAt' => $at('11:00'), 'endAt' => $at('12:00'), 'durationMinutes' => 45, 'description' => 'Adjacent block'])->assertCreated()->assertJsonPath('durationMinutes', 45);
        $this->assertApiError($this->log('tsk-home', ['startAt' => $at('13:00'), 'endAt' => $at('14:00'), 'durationMinutes' => 90, 'description' => 'Too long']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->log('tsk-home', ['startAt' => $at('15:00'), 'endAt' => $at('14:00'), 'description' => 'Backwards']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.endAt', 'The interval must end after it starts.');
        $this->assertApiError($this->log('tsk-home', ['startAt' => $at('15:00'), 'description' => 'No end given']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->log('tsk-home', ['businessDate' => $this->day(-26), 'startAt' => $at('15:00'), 'endAt' => $at('16:00'), 'description' => 'Wrong date']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.businessDate', 'The interval does not start on this business date.');
        $this->assertSame(2, WorkLog::query()->where('employee_id', $this->emp('ali'))->whereDate('business_date', $date)->count());
    }

    public function test_task_work_logs_are_visible_to_their_owner_and_the_manager(): void
    {
        $task = $this->id('tsk-guidelines');
        $own = $this->as('ali')->getApi("/tasks/$task/work-logs")->assertOk()->json('items');
        $this->assertNotEmpty($own);
        $this->assertSame([$this->emp('ali')], array_values(array_unique(array_column($own, 'employeeId'))));
        $this->assertCount(count($own), $this->as('hamza')->getApi("/tasks/$task/work-logs")->json('items'));
        $this->assertSame([], $this->as('zara')->getApi("/tasks/$task/work-logs")->assertOk()->json('items'));
        $this->assertApiError($this->as('fatima')->getApi("/tasks/$task/work-logs"), 404, 'NOT_FOUND');
    }

    public function test_work_log_listing_for_self_and_team(): void
    {
        $mine = $this->as('ali')->getApi('/worklogs')->assertOk();
        $mine->assertJsonPath('canReview', false);
        $this->assertNotEmpty($mine->json('items'));
        foreach ($mine->json('items') as $row) {
            $this->assertSame($this->emp('ali'), $row['employeeId']);
            $this->assertNotSame('', $row['taskTitle']);
        }
        $dates = array_column($mine->json('items'), 'businessDate');
        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates);
        $this->assertCount(6, $mine->json('assignable')); // open tasks assigned to Ali, drafts and closed ones excluded
        $this->assertNotContains($this->id('tsk-cat-cover'), array_column($mine->json('assignable'), 'id'));
        $this->assertApiError($this->getApi('/worklogs?scope=team'), 403, 'FORBIDDEN');

        $pending = $this->getApi('/worklogs?status=SUBMITTED')->json('items');
        $this->assertSame(['SUBMITTED'], array_values(array_unique(array_column($pending, 'status'))));
        $from = $this->day(-3);
        foreach ($this->getApi("/worklogs?from=$from&to=".$this->day(-1))->json('items') as $row) {
            $this->assertGreaterThanOrEqual($from, $row['businessDate']);
        }
        $page = $this->getApi('/worklogs?limit=3')->assertOk();
        $this->assertCount(3, $page->json('items'));
        $this->assertNotNull($page->json('nextCursor'));

        $team = $this->as('hamza')->getApi('/worklogs?scope=team')->assertOk();
        $team->assertJsonPath('canReview', true)->assertJsonPath('assignable', []);
        $people = array_values(array_unique(array_column($team->json('items'), 'employeeId')));
        $this->assertEqualsCanonicalizing([$this->emp('ali'), $this->emp('fatima'), $this->emp('usman'), $this->emp('hira')], $people);
        $this->assertSame([], $this->getApi('/worklogs')->json('items')); // the manager has none of their own
        // The owner has no work-log review capability.
        $this->assertApiError($this->as('ayesha')->getApi('/worklogs?scope=team'), 403, 'FORBIDDEN');
    }

    public function test_work_log_decisions_and_nobody_reviews_their_own(): void
    {
        $log = WorkLog::query()->where('employee_id', $this->emp('ali'))->where('status', 'SUBMITTED')->orderBy('id')->firstOrFail();
        $other = WorkLog::query()->where('employee_id', $this->emp('fatima'))->where('status', 'SUBMITTED')->orderBy('id')->firstOrFail();

        $this->assertApiError($this->as('ali')->postApi("/worklogs/{$log->id}/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('zara')->postApi("/worklogs/{$log->id}/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ayesha')->postApi("/worklogs/{$log->id}/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');

        $this->as('hamza');
        $this->assertApiError($this->postApi("/worklogs/{$log->id}/decision", ['decision' => 'MAYBE']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/worklogs/{$log->id}/decision", ['decision' => 'APPROVE', 'approvedMinutes' => $log->duration_minutes + 1]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.approvedMinutes', "Approve between 0 and {$log->duration_minutes} minutes.");
        $this->assertApiError($this->postApi("/worklogs/{$log->id}/decision", ['decision' => 'REJECT']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');

        $approved = $this->postApi("/worklogs/{$log->id}/decision", ['decision' => 'APPROVE', 'approvedMinutes' => 60])->assertOk();
        $approved->assertJsonPath('status', 'APPROVED')->assertJsonPath('approvedMinutes', 60)->assertJsonPath('reviewerId', $this->emp('hamza'));
        $this->assertApiError($this->postApi("/worklogs/{$log->id}/decision", ['decision' => 'REJECT', 'reason' => 'Changed my mind']), 409, 'INVALID_TRANSITION');
        $this->assertSame(1, AuditEvent::query()->where('action', 'worklog.approve')->where('target_id', $log->id)->count());

        $this->postApi("/worklogs/{$other->id}/decision", ['decision' => 'REJECT', 'reason' => 'No matching attendance'])->assertOk()
            ->assertJsonPath('status', 'REJECTED')->assertJsonPath('approvedMinutes', 0)->assertJsonPath('decisionReason', 'No matching attendance');
        // Default approval takes the full duration.
        $full = WorkLog::query()->where('employee_id', $this->emp('usman'))->where('status', 'SUBMITTED')->firstOrFail();
        $this->postApi("/worklogs/{$full->id}/decision", ['decision' => 'APPROVE'])->assertOk()->assertJsonPath('approvedMinutes', $full->duration_minutes);

        // A manager's own log cannot be decided by that manager; logs outside the team are not found.
        $own = WorkLog::query()->create(['organization_id' => Demo::org(), 'employee_id' => $this->emp('hamza'), 'task_id' => $this->id('tsk-hero'),
            'business_date' => $this->day(-2), 'duration_minutes' => 60, 'description' => 'Briefing prep', 'source' => 'MEETING', 'status' => 'SUBMITTED']);
        $this->assertApiError($this->postApi("/worklogs/{$own->id}/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $outside = WorkLog::query()->create(['organization_id' => Demo::org(), 'employee_id' => $this->emp('sana'), 'task_id' => $this->id('tsk-hero'),
            'business_date' => $this->day(-2), 'duration_minutes' => 60, 'description' => 'HR onboarding', 'source' => 'MEETING', 'status' => 'SUBMITTED']);
        $this->assertApiError($this->postApi("/worklogs/{$outside->id}/decision", ['decision' => 'APPROVE']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/worklogs/not-a-uuid/decision', ['decision' => 'APPROVE']), 404, 'NOT_FOUND');
        $this->assertSame('SUBMITTED', WorkLog::query()->findOrFail($own->id)->status);
    }
}
