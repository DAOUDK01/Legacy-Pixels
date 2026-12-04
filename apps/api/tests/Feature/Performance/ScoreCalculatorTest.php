<?php

namespace Tests\Feature\Performance;

use App\Domain\Performance\ScoreCalculator;
use App\Models\ApprovalCredit;
use App\Models\TaskBaselineRevision;
use Tests\TestCase;

/**
 * The productivity calculation of section 13 on inputs built by each test (acceptance criterion AC07):
 * the 88.0 example, zero denominators, missing daily logs, a cancelled task, a reassignment, reviewer
 * delay, a late revision and a reopen.
 */
class ScoreCalculatorTest extends TestCase
{
    use BuildsScoreInputs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDemoOrganization();
    }

    private function compute(string $persona, string $start = self::START, string $end = self::END): array
    {
        return app(ScoreCalculator::class)->compute($this->emp($persona), $start, $end);
    }

    public function test_normative_example_returns_88_point_0_with_every_input_stored(): void
    {
        $tasks = $this->buildNormativeExample('hira');

        $result = $this->compute('hira');
        $c = $this->byKey($result['components']);

        $this->assertSame(['A', 'O', 'Q', 'D', 'L'], array_column($result['components'], 'key'));
        $this->assertSame([0.25, 0.3, 0.2, 0.15, 0.1], array_column($result['components'], 'weight'));
        $this->assertSame([90.0, 4320, 4800], [$c['A']['value'], $c['A']['numerator'], $c['A']['denominator']]);
        $this->assertSame([80.0, 16, 20], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator']]);
        $this->assertSame([85.0, 1360, 16], [$c['Q']['value'], $c['Q']['numerator'], $c['Q']['denominator']]);
        $this->assertSame([100.0, 16, 16], [$c['D']['value'], $c['D']['numerator'], $c['D']['denominator']]);
        $this->assertSame([95.0, 4560, 4800], [$c['L']['value'], $c['L']['numerator'], $c['L']['denominator']]);
        $this->assertSame(88.0, $result['weightedScore']);
        $this->assertSame(1.0, $result['coverageWeight']);
        $this->assertTrue($result['comparable']);
        $this->assertSame(1, $result['formulaVersion']);
        $this->assertSame(1, $result['policyVersion']);

        foreach ($result['components'] as $component) {
            $this->assertFalse($component['provisional'], "{$component['key']} should be settled in a closed period");
            $this->assertSame(['key', 'label', 'weight', 'numerator', 'denominator', 'value', 'provisional', 'explanation', 'sources'], array_keys($component));
            foreach ($component['sources'] as $source) {
                $this->assertSame(['type', 'id', 'label'], array_keys($source));
            }
        }
        // Output sources are the committed tasks, including the cancelled one that stays in the denominator.
        $this->assertSame([$tasks['first']->id, $tasks['second']->id, $tasks['cancelled']->id], array_column($c['O']['sources'], 'id'));
        $this->assertSame('task', $c['O']['sources'][0]['type']);
        $this->assertStringContainsString('cancelled without credit', $c['O']['sources'][2]['label']);

        // Evidence rows carry numerator, denominator, source type/id and the source version.
        $evidence = collect($result['evidence']);
        $this->assertCount(10, $evidence->where('component', 'A')->where('sourceType', 'daily_attendance'));
        $this->assertCount(10, $evidence->where('component', 'L')->where('sourceType', 'work_log'));
        $quality = $evidence->where('component', 'Q')->where('sourceType', 'review_decision')->values();
        $this->assertCount(2, $quality);
        $this->assertSame([720.0, 8.0, 1], [$quality[0]['numerator'], $quality[0]['denominator'], $quality[0]['sourceVersion']]);
        $onTime = $evidence->where('component', 'D')->where('sourceType', 'submission')->values();
        $this->assertSame([8.0, 8.0, 1], [$onTime[0]['numerator'], $onTime[0]['denominator'], $onTime[0]['sourceVersion']]);
    }

    public function test_overtime_never_lifts_attendance_and_incomplete_days_are_provisional(): void
    {
        $this->day('hira', '2025-06-02', 480, 480);
        $this->day('hira', '2025-06-03', 480, 240);
        // Ten hours of presence on an eight-hour day cannot make up for the half day above.
        $this->day('hira', '2025-06-04', 480, 600, 'PRESENT', ['overtime_minutes' => 120]);
        // Leave, holidays and days off carry no eligible scheduled minutes.
        $this->day('hira', '2025-06-05', 0, 0, 'LEAVE');
        $this->day('hira', '2025-06-06', 0, 0, 'HOLIDAY');
        $this->day('hira', '2025-06-07', 0, 300, 'OFF');

        $a = $this->byKey($this->compute('hira')['components'])['A'];
        $this->assertSame([83.33, 1200, 1440, false], [$a['value'], $a['numerator'], $a['denominator'], $a['provisional']]);

        $this->day('hira', '2025-06-09', 480, 300, 'INCOMPLETE', ['provisional' => true]);
        $a = $this->byKey($this->compute('hira')['components'])['A'];
        $this->assertSame([78.13, 1500, 1920, true], [$a['value'], $a['numerator'], $a['denominator'], $a['provisional']]);
        $this->assertStringContainsString('1 incomplete day(s)', $a['explanation']);
        $this->assertStringContainsString('(incomplete)', collect($a['sources'])->last()['label']);
    }

    public function test_components_without_a_valid_denominator_are_not_applicable_and_reduce_coverage(): void
    {
        // Nothing at all: every component is N/A and there is no score.
        $empty = $this->compute('bilal');
        $this->assertNull($empty['weightedScore']);
        $this->assertSame(0.0, $empty['coverageWeight']);
        foreach ($empty['components'] as $component) {
            $this->assertNull($component['value']);
            $this->assertNull($component['numerator']);
            $this->assertNull($component['denominator']);
        }

        // Attendance and work logs only: O, Q and D have no denominator.
        $anyTask = $this->task('zara', '2025-09-15', '3.00', 'IN_PROGRESS');
        foreach (array_slice(self::DAYS, 0, 5) as $date) {
            $this->day('bilal', $date, 480, 456);
            $this->log('bilal', $anyTask, $date, 300, 300);
        }
        // A zero-point task and a draft create no denominator either.
        $zero = $this->accepted('bilal', '2025-06-12', '0.00', '40.00');
        $this->task('bilal', '2025-06-13', '5.00', 'DRAFT');

        $result = $this->compute('bilal');
        $c = $this->byKey($result['components']);
        $this->assertSame(95.0, $c['A']['value']);
        $this->assertSame(100.0, $c['L']['value']);
        foreach (['O', 'Q', 'D'] as $key) {
            $this->assertNull($c[$key]['value'], "$key must be N/A");
            $this->assertNull($c[$key]['denominator']);
            $this->assertSame([], $c[$key]['sources']);
        }
        $this->assertSame('No committed output points in this period.', $c['O']['explanation']);
        $this->assertSame(0.35, $result['coverageWeight']);
        $this->assertFalse($result['comparable']);
        // Normalized over the applicable weights only: (95 x 25 + 100 x 10) / 35.
        $this->assertSame(96.4, $result['weightedScore']);
        $this->assertNotNull($zero->id);
    }

    public function test_a_task_without_a_due_date_counts_in_the_period_it_was_approved(): void
    {
        $this->accepted('hira', '2025-06-10', '10.00', '90.00');
        // Undated, approved inside the period: counts for output and quality, never for deadlines.
        $inside = $this->task('hira', '2025-06-12', '5.00', 'SUBMITTED', ['baseline_due_at' => null, 'due_at' => null]);
        $this->approve($inside, $this->submit($inside, '2025-06-12'), '80.00', '2025-06-12');
        // Undated, approved after the period: belongs to that later period only.
        $later = $this->task('hira', '2025-06-12', '7.00', 'SUBMITTED', ['baseline_due_at' => null, 'due_at' => null]);
        $this->approve($later, $this->submit($later, '2025-07-15'), '50.00', '2025-07-15');
        // Undated and not approved yet: no period at all.
        $this->task('hira', '2025-06-12', '9.00', 'IN_PROGRESS', ['baseline_due_at' => null, 'due_at' => null]);

        $c = $this->byKey($this->compute('hira')['components']);
        $this->assertSame([15, 15], [$c['O']['numerator'], $c['O']['denominator']]);
        $this->assertSame([1300, 15], [$c['Q']['numerator'], $c['Q']['denominator']]);
        $this->assertSame([10, 10], [$c['D']['numerator'], $c['D']['denominator']]);

        $july = $this->byKey($this->compute('hira', '2025-07-01', '2025-07-31')['components']);
        $this->assertSame([7, 7], [$july['O']['numerator'], $july['O']['denominator']]);
        $this->assertNull($july['D']['value']);
    }

    public function test_a_zero_point_task_cannot_skew_quality(): void
    {
        $this->accepted('hira', '2025-06-10', '10.00', '90.00');
        $this->accepted('hira', '2025-06-11', '0.00', '10.00');

        $q = $this->byKey($this->compute('hira')['components'])['Q'];
        $this->assertSame([90.0, 900, 10], [$q['value'], $q['numerator'], $q['denominator']]);
    }

    public function test_a_missing_daily_log_scores_zero_for_that_day_so_omission_cannot_raise_accuracy(): void
    {
        $task = $this->task('hira', '2025-09-15', '3.00', 'IN_PROGRESS');
        foreach (array_slice(self::DAYS, 0, 4) as $date) {
            $this->day('hira', $date);
        }
        foreach (array_slice(self::DAYS, 0, 3) as $date) {
            $this->log('hira', $task, $date, 400, 400);
        }

        // Three perfect days and one scheduled day without any log: 3 x 480 / 4 x 480, not 100.
        $l = $this->byKey($this->compute('hira')['components'])['L'];
        $this->assertSame([75.0, 1440, 1920, false], [$l['value'], $l['numerator'], $l['denominator'], $l['provisional']]);
        $this->assertStringContainsString('1 scheduled day(s) without a work log score zero.', $l['explanation']);
        $this->assertStringContainsString('2025-06-05: no work log', $l['sources'][0]['label']);

        // Logging the day — even with half of it rejected — can only be better than leaving it out.
        $log = $this->log('hira', $task, self::DAYS[3], 240, 120);
        $l = $this->byKey($this->compute('hira')['components'])['L'];
        $this->assertSame([87.5, 1680, 1920], [$l['value'], $l['numerator'], $l['denominator']]);
        $this->assertSame($log->id, $l['sources'][0]['id']);

        // A log that is still waiting for review is neither accepted nor rejected: provisional, not counted.
        $this->day('hira', self::DAYS[4]);
        $this->log('hira', $task, self::DAYS[4], 300, null, 'SUBMITTED');
        $l = $this->byKey($this->compute('hira')['components'])['L'];
        $this->assertSame([87.5, 1680, 1920, true], [$l['value'], $l['numerator'], $l['denominator'], $l['provisional']]);

        // A rejected log counts as submitted with nothing accepted; a log on an unscheduled day is
        // weighted by its own minutes.
        $this->day('hira', self::DAYS[5]);
        $this->log('hira', $task, self::DAYS[5], 200, null, 'REJECTED');
        $this->log('hira', $task, '2025-06-14', 120, 120);
        $l = $this->byKey($this->compute('hira')['components'])['L'];
        $this->assertSame([71.43, 1800, 2520], [$l['value'], $l['numerator'], $l['denominator']]);
    }

    public function test_a_cancelled_task_changes_the_denominator_only_through_its_credit_disposition(): void
    {
        $this->accepted('hira', '2025-06-10', '5.00', '80.00');
        $cancelled = $this->task('hira', '2025-06-12', '5.00', 'CANCELLED', ['credit_disposition' => 'NO_CREDIT']);

        // No credit and no baseline revision: still committed (O), but no longer due (D).
        $c = $this->byKey($this->compute('hira')['components']);
        $this->assertSame([50.0, 5, 10, false], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator'], $c['O']['provisional']]);
        $this->assertSame([100.0, 5, 5], [$c['D']['value'], $c['D']['numerator'], $c['D']['denominator']]);
        $this->assertSame([80.0, 400, 5], [$c['Q']['value'], $c['Q']['numerator'], $c['Q']['denominator']]);

        // The manager removed it from the commitment (a baseline revision): the denominator shrinks.
        $cancelled->forceFill(['credit_disposition' => 'REMOVE_FROM_COMMITMENT'])->save();
        TaskBaselineRevision::query()->create([
            'task_id' => $cancelled->id, 'baseline_version' => 2, 'points_before' => '5.00', 'points_after' => '0.00',
            'reason' => 'Client dropped the deliverable', 'approver_id' => $this->emp('hamza'), 'effective_at' => now(),
        ]);
        $o = $this->byKey($this->compute('hira')['components'])['O'];
        $this->assertSame([100.0, 5, 5], [$o['value'], $o['numerator'], $o['denominator']]);
    }

    public function test_a_reassignment_moves_the_commitment_only_through_a_baseline_revision(): void
    {
        $task = $this->task('ali', '2025-06-10', '8.00', 'IN_PROGRESS');
        $this->accepted('ali', '2025-06-11', '2.00', '90.00');
        $this->accepted('fatima', '2025-06-11', '2.00', '90.00');

        $this->assertSame([20.0, 2, 10], $this->outputOf('ali'));
        $this->assertSame([100.0, 2, 2], $this->outputOf('fatima'));

        // Reassigned with an approved baseline revision: the 8 points leave Ali's commitment for Fatima's.
        $this->reassign($task, 'ali', 'fatima');
        $this->assertSame([100.0, 2, 2], $this->outputOf('ali'));
        $this->assertSame([20.0, 2, 10], $this->outputOf('fatima'));

        // The assignee field changing again without a baseline revision moves nothing.
        $this->reassign($task, 'fatima', 'usman', withBaselineRevision: false);
        $this->assertSame([20.0, 2, 10], $this->outputOf('fatima'));
        $this->assertNull($this->byKey($this->compute('usman')['components'])['O']['value']);
    }

    /** @return array{0:?float,1:int|float|null,2:int|float|null} */
    private function outputOf(string $persona): array
    {
        $o = $this->byKey($this->compute($persona)['components'])['O'];

        return [$o['value'], $o['numerator'], $o['denominator']];
    }

    public function test_reviewer_delay_does_not_penalize_the_employee(): void
    {
        // Submitted an hour before the agreed due time, approved nine days later.
        $task = $this->task('hira', '2025-06-10', '8.00', 'SUBMITTED');
        $this->approve($task, $this->submit($task, '2025-06-10', '17:00'), '85.00', '2025-06-19');

        $d = $this->byKey($this->compute('hira')['components'])['D'];
        $this->assertSame([100.0, 8, 8, false], [$d['value'], $d['numerator'], $d['denominator'], $d['provisional']]);
        $this->assertStringContainsString('(on time)', $d['sources'][0]['label']);
    }

    public function test_a_late_revision_fails_on_time_unless_the_baseline_deadline_changed(): void
    {
        // v1 on time, revision requested, v2 submitted two days after the agreed due time and approved.
        $task = $this->task('hira', '2025-06-10', '8.00', 'SUBMITTED');
        $this->requestRevision($task, $this->submit($task, '2025-06-09', '15:00', 1), '2025-06-10');
        $this->approve($task, $this->submit($task, '2025-06-12', '15:00', 2), '85.00', '2025-06-13');
        $this->accepted('hira', '2025-06-16', '2.00', '85.00');

        $c = $this->byKey($this->compute('hira')['components']);
        // The output is accepted (once, however many versions there were) but it was not on time.
        $this->assertSame([100.0, 10, 10], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator']]);
        $this->assertSame([20.0, 2, 10, false], [$c['D']['value'], $c['D']['numerator'], $c['D']['denominator'], $c['D']['provisional']]);
        $this->assertStringContainsString('(late)', $c['D']['sources'][0]['label']);
        $this->assertStringContainsString('1 accepted task(s) were submitted after the agreed due time.', $c['D']['explanation']);

        // An operational date change alone keeps the agreed baseline, so the revision is still late.
        $task->forceFill(['due_at' => $this->local('2025-06-13')])->save();
        $this->assertSame(20.0, $this->byKey($this->compute('hira')['components'])['D']['value']);

        // An approved deadline baseline change applies: v2 now beats the agreed due time.
        TaskBaselineRevision::query()->create([
            'task_id' => $task->id, 'baseline_version' => 2, 'due_before' => $this->local('2025-06-10'), 'due_after' => $this->local('2025-06-13'),
            'reason' => 'Client changed the scope', 'approver_id' => $this->emp('hamza'), 'effective_at' => now(),
        ]);
        $task->forceFill(['baseline_due_at' => $this->local('2025-06-13'), 'baseline_version' => 2])->save();
        $d = $this->byKey($this->compute('hira')['components'])['D'];
        $this->assertSame([100.0, 10, 10], [$d['value'], $d['numerator'], $d['denominator']]);
    }

    public function test_due_work_without_accepted_output_stays_in_the_denominator_as_incomplete(): void
    {
        $this->accepted('hira', '2025-06-10', '6.00', '90.00');
        $pending = $this->task('hira', '2025-06-12', '4.00', 'SUBMITTED');
        $this->submit($pending, '2025-06-12', '10:00');

        $c = $this->byKey($this->compute('hira')['components']);
        $this->assertSame([60.0, 6, 10, true], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator'], $c['O']['provisional']]);
        $this->assertSame([60.0, 6, 10, true], [$c['D']['value'], $c['D']['numerator'], $c['D']['denominator'], $c['D']['provisional']]);
        $this->assertStringContainsString('(incomplete)', $c['D']['sources'][1]['label']);
        $this->assertFalse($c['Q']['provisional']);
        // Uploads and extra submission versions are never output: only the credit counts.
        $this->assertSame(1, ApprovalCredit::query()->where('credited_employee_id', $this->emp('hira'))->count());
    }

    public function test_reopened_work_makes_the_calculation_provisional(): void
    {
        $kept = $this->accepted('hira', '2025-06-10', '8.00', '90.00');
        $reopened = $this->accepted('hira', '2025-06-12', '8.00', '70.00');

        $before = $this->byKey($this->compute('hira')['components']);
        $this->assertSame([80.0, false], [$before['Q']['value'], $before['Q']['provisional']]);
        $this->assertSame(100.0, $before['O']['value']);

        $this->reopen($reopened);

        // The acceptance is invalidated prospectively: the original approval and credit rows remain,
        // but the task no longer counts as accepted until it is approved again.
        $c = $this->byKey($this->compute('hira')['components']);
        $this->assertSame([90.0, 720, 8, true], [$c['Q']['value'], $c['Q']['numerator'], $c['Q']['denominator'], $c['Q']['provisional']]);
        $this->assertStringContainsString('1 reopened task(s)', $c['Q']['explanation']);
        $this->assertSame([50.0, 8, 16, true], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator'], $c['O']['provisional']]);
        $this->assertSame([50.0, 8, 16, true], [$c['D']['value'], $c['D']['numerator'], $c['D']['denominator'], $c['D']['provisional']]);
        $this->assertStringContainsString('reopened', $c['O']['sources'][1]['label']);
        $this->assertSame(2, ApprovalCredit::query()->where('task_id', $reopened->id)->count());

        // Approved again on a new version: one active credit, counted once, with the new decision's rubric score.
        $this->approve($reopened, $this->submit($reopened, '2025-06-20', '10:00', 2), '100.00', '2025-06-21');
        $c = $this->byKey($this->compute('hira')['components']);
        $this->assertSame([95.0, false], [$c['Q']['value'], $c['Q']['provisional']]);
        $this->assertSame([100.0, 16, 16], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator']]);
        $this->assertSame([50.0, 8, 16], [$c['D']['value'], $c['D']['numerator'], $c['D']['denominator']]); // the accepted version came after the due time
        $this->assertNotNull($kept->id);
    }

    public function test_a_running_period_is_provisional_and_ignores_the_unfinished_day_and_work_not_yet_due(): void
    {
        $this->travelTo($this->local('2025-06-11', '10:00'));
        $this->day('hira', '2025-06-09', 480, 480);
        $this->day('hira', '2025-06-10', 480, 240);
        $this->day('hira', '2025-06-11', 480, 30, 'INCOMPLETE'); // today, still in progress
        $done = $this->accepted('hira', '2025-06-10', '5.00', '90.00');
        $this->task('hira', '2025-06-11', '5.00', 'IN_PROGRESS'); // due at 18:00 today
        $this->task('hira', '2025-06-20', '5.00', 'ASSIGNED');
        $this->log('hira', $done, '2025-06-09', 300, 300);
        $this->log('hira', $done, '2025-06-10', 300, 300);

        $result = $this->compute('hira', '2025-06-01', '2025-06-11');
        $c = $this->byKey($result['components']);
        $this->assertSame([75.0, 720, 960], [$c['A']['value'], $c['A']['numerator'], $c['A']['denominator']]);
        $this->assertSame([100.0, 5, 5], [$c['O']['value'], $c['O']['numerator'], $c['O']['denominator']]);
        $this->assertSame([100.0, 960, 960], [$c['L']['value'], $c['L']['numerator'], $c['L']['denominator']]);
        $this->assertTrue($result['provisional']);
        foreach ($result['components'] as $component) {
            $this->assertTrue($component['provisional']);
        }

        // Once the due time has passed the unfinished task is committed and shown as incomplete.
        $this->travelTo($this->local('2025-06-11', '19:00'));
        $o = $this->byKey($this->compute('hira', '2025-06-01', '2025-06-11')['components'])['O'];
        $this->assertSame([50.0, 5, 10], [$o['value'], $o['numerator'], $o['denominator']]);
    }
}
