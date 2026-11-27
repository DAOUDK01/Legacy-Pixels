<?php

namespace Tests\Feature\Payroll;

use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Support\PayrollHash;
use Database\Seeders\Demo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Draft generation for an open period (specification section 14): effective-dated profiles, proration,
 * hourly minutes, validated overtime with its rate basis, fixed-precision money and integer minutes.
 */
class PayrollDraftTest extends PayrollTestCase
{
    private PayrollPeriod $open;

    private string $start;

    private string $end;

    private int $days;

    protected function setUp(): void
    {
        parent::setUp();
        // pp-0 is the current, open period without a run. The test owns its attendance and overtime inputs.
        $this->open = $this->quietPeriod('pp-0');
        $this->start = $this->open->start_date->toDateString();
        $this->end = $this->open->end_date->toDateString();
        $this->days = (int) $this->open->start_date->diffInDays($this->open->end_date) + 1;
    }

    private function day(int $n): string
    {
        return $this->open->start_date->copy()->addDays($n - 1)->toDateString();
    }

    /** @return array<string,mixed> RunDetail of the generated draft */
    private function generate(): array
    {
        $run = $this->as('omar')->postApi('/payroll-runs', ['periodId' => $this->open->id])->assertOk()->json();

        return $this->getApi('/payroll-runs/'.$run['id'])->assertOk()->json();
    }

    private function sum(string $a, string $b): string
    {
        return (string) \Brick\Math\BigDecimal::of($a)->plus($b)->toScale(2);
    }

    private function components(array $line, string $category = 'BASE'): array
    {
        return array_values(array_filter($line['components'], static fn ($c) => $c['category'] === $category));
    }

    public function test_payroll_officer_generates_a_draft_for_an_open_period(): void
    {
        $response = $this->as('omar')->postApi('/payroll-runs', ['periodId' => $this->open->id])->assertOk();
        $response->assertJsonPath('state', 'DRAFT')->assertJsonPath('revision', 1)->assertJsonPath('version', 1)->assertJsonPath('periodId', $this->open->id)
            ->assertJsonPath('preparedBy', $this->emp('omar'))->assertJsonPath('approvals', [])->assertJsonPath('exports', [])
            ->assertJsonPath('totals', ['gross' => '1445000.00', 'deductions' => '0.00', 'net' => '1445000.00', 'currency' => 'PKR', 'employees' => 10]);
        $runId = $response->json('id');
        $this->assertSame(PayrollHash::forRun($runId), $response->json('inputHash'));
        $this->assertTrue($this->audited('payroll.run.create', $runId));

        $detail = $this->getApi("/payroll-runs/$runId")->assertOk()->json();
        $this->assertCount(10, $detail['lines']); // active staff only: no suspended or invited records
        $this->assertNotContains($this->emp('kamran'), array_column($detail['lines'], 'employeeId'));
        $ali = $this->lineOf($detail, 'ali');
        $this->assertSame(['100000.00', '0.00', '100000.00', []], [$ali['gross'], $ali['deductions'], $ali['net'], $ali['exceptions']]);
        $this->assertSame($this->id('cp-emp-ali'), $ali['compensationProfileId']);
        $this->assertCount(1, $ali['components']);
        $base = $ali['components'][0];
        $this->assertSame(['BASE', 'Monthly base (calendar-day proration, full period)', '100000.00', 'APPROVED', $this->emp('omar'), $this->emp('ayesha')], [
            $base['category'], $base['description'], $base['amount'], $base['status'], $base['proposedBy'], $base['approvedBy'],
        ]);
        // Only the owner's own line is open in a clean period.
        $this->assertSame(1, $detail['exceptionCount']);
        $this->assertSame(["Owner's own payroll line requires a recorded exception"], $this->lineOf($detail, 'ayesha')['exceptions']);

        // The wage profile and the attendance inputs are frozen on the line.
        $line = PayrollLine::query()->find($ali['id']);
        $this->assertSame('MONTHLY', $line->wage_snapshot['basis']);
        $this->assertSame($this->id('cp-emp-ali'), $line->wage_snapshot['segments'][0]['profileId']);
        $this->assertSame([$this->start, $this->end], [$line->attendance_snapshot['from'], $line->attendance_snapshot['to']]);

        // One active revision per period.
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => $this->open->id]), 409, 'INVALID_TRANSITION');
        $this->assertSame(1, PayrollRun::query()->where('period_id', $this->open->id)->count());
    }

    public function test_draft_generation_guards(): void
    {
        $this->assertApiError($this->as('ayesha')->postApi('/payroll-runs', ['periodId' => $this->open->id]), 403, 'FORBIDDEN'); // the owner approves, never prepares
        $this->as('omar');
        $this->assertApiError($this->postApi('/payroll-runs', []), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.periodId', 'Choose a payroll period.');
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => (string) Str::uuid7()]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => $this->open->id, 'state' => 'LOCKED']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.state', 'Unknown property.');
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => $this->id('pp-2')]), 409, 'INVALID_TRANSITION'); // closed period
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => $this->id('pp-1')]), 409, 'INVALID_TRANSITION'); // run-1 is active
        $this->assertSame(0, PayrollRun::query()->where('period_id', $this->open->id)->count());
    }

    public function test_missing_wage_profile_stops_generation(): void
    {
        DB::table('compensation_profiles')->where('employee_id', $this->emp('hira'))->update(['effective_to' => $this->open->start_date->copy()->subDay()->toDateString()]);
        $response = $this->as('omar')->postApi('/payroll-runs', ['periodId' => $this->open->id]);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Hira Aslam', $response->json('message'));
        $this->assertSame(0, PayrollRun::query()->where('period_id', $this->open->id)->count());
        $this->assertSame(0, PayrollLine::query()->whereNotIn('run_id', [$this->id('run-1'), $this->id('run-2')])->count());
    }

    public function test_mid_period_rate_change_splits_the_monthly_base(): void
    {
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-ali'))->update(['effective_to' => $this->day(15)]);
        $raise = $this->profile('ali', $this->day(16), null, 'MONTHLY', '120000');

        $ali = $this->lineOf($this->generate(), 'ali');
        $base = $this->components($ali);
        $this->assertCount(2, $base);
        $first = $this->prorated('100000', 15, $this->days);
        $second = $this->prorated('120000', $this->days - 15, $this->days);
        $this->assertSame([$first, $second], array_column($base, 'amount'));
        $this->assertSame(["15/{$this->days} days", ($this->days - 15)."/{$this->days} days"], array_column($base, 'quantity'));
        $this->assertSame(['100000.00', '120000.00'], array_column($base, 'unitRate'));
        $this->assertStringContainsString("15 of {$this->days} days, {$this->start} to ".$this->day(15), $base[0]['description']);
        // Each displayed component is rounded half-up to minor units, then the displayed values are summed.
        $this->assertSame($this->sum($first, $second), $ali['gross']);
        $this->assertSame($ali['gross'], $ali['net']);
        $this->assertSame($raise, $ali['compensationProfileId']);
        $this->assertSame([], $ali['exceptions']);
        $this->assertCount(2, PayrollLine::query()->find($ali['id'])->wage_snapshot['segments']);
    }

    public function test_a_new_hire_is_paid_for_the_employed_calendar_days_only(): void
    {
        DB::table('employees')->where('id', $this->emp('zara'))->update(['start_date' => $this->day(11)]);
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-zara'))->update(['effective_from' => $this->day(11)]);
        $zara = $this->lineOf($this->generate(), 'zara');
        $this->assertSame($this->prorated('150000', $this->days - 10, $this->days), $zara['gross']);
        $this->assertSame([], $zara['exceptions']);
    }

    public function test_a_rate_gap_and_overlapping_rates_are_blocking_exceptions(): void
    {
        // Fatima's rate only starts on day 6; Usman has two rates in force at once.
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-fatima'))->update(['effective_from' => $this->day(6)]);
        $this->profile('usman', $this->day(10), null, 'MONTHLY', '99000');
        $detail = $this->generate();
        $fatima = $this->lineOf($detail, 'fatima');
        $this->assertSame(['Missing compensation profile for 5 day(s) of the period'], $fatima['exceptions']);
        $this->assertSame($this->prorated('110000', $this->days - 5, $this->days), $fatima['gross']);
        $usman = $this->lineOf($detail, 'usman');
        $this->assertSame(['Overlapping rate periods'], $usman['exceptions']);
        // The later rate wins from its start date, so no day is ever paid twice.
        $this->assertSame($this->sum($this->prorated('95000', 9, $this->days), $this->prorated('99000', $this->days - 9, $this->days)), $usman['gross']);
    }

    public function test_hourly_base_is_credited_minutes_times_the_effective_rate_split_on_a_rate_change(): void
    {
        // Hira is hourly. 1410 credited minutes at 601.75/h = 14141.125 -> 14141.13 (half-up, never banker's rounding).
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-hira'))->update(['base_rate' => '601.75']);
        $this->attendance('hira', $this->day(1), 480, 480);
        $this->attendance('hira', $this->day(2), 480, 450);
        $this->attendance('hira', $this->day(20), 480, 480);

        $hira = $this->lineOf($this->generate(), 'hira');
        $this->assertSame('HOURLY', $hira['basis']);
        $this->assertSame([1440, 1410], [$hira['scheduledMinutes'], $hira['payableMinutes']]);
        $base = $this->components($hira);
        $this->assertCount(1, $base);
        $this->assertSame(['Approved payable minutes x hourly rate', '1410 min', '601.75', '14141.13', 'APPROVED'], [
            $base[0]['description'], $base[0]['quantity'], $base[0]['unitRate'], $base[0]['amount'], $base[0]['status'],
        ]);
        $this->assertSame('14141.13', $hira['net']);
        $this->assertSame(1410, PayrollLine::query()->find($hira['id'])->attendance_snapshot['creditedMinutes']);
    }

    public function test_hourly_rate_change_splits_the_payable_minutes(): void
    {
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-hira'))->update(['effective_to' => $this->day(15)]);
        $this->profile('hira', $this->day(16), null, 'HOURLY', '660');
        $this->attendance('hira', $this->day(1), 480, 480);
        $this->attendance('hira', $this->day(2), 480, 450);
        $this->attendance('hira', $this->day(20), 480, 475);

        $hira = $this->lineOf($this->generate(), 'hira');
        $base = $this->components($hira);
        $this->assertSame(['930 min', '475 min'], array_column($base, 'quantity'));
        $this->assertSame(['600.00', '660.00'], array_column($base, 'unitRate'));
        $this->assertSame(['9300.00', '5225.00'], array_column($base, 'amount')); // 930 x 600 / 60 and 475 x 660 / 60
        $this->assertSame('14525.00', $hira['gross']);
        $this->assertSame(1405, $hira['payableMinutes']);
    }

    public function test_validated_overtime_becomes_a_proposed_component_that_records_its_rate_basis(): void
    {
        $full = $this->overtime('ali', $this->day(5));                                                  // 120 min, full rate x1.5
        $premium = $this->overtime('fatima', $this->day(6), ['approved_minutes' => 60, 'rate_basis' => 'PREMIUM_ONLY']);
        $this->overtime('usman', $this->day(7), ['status' => 'MANAGER_RECOMMENDED', 'approved_minutes' => null]); // not validated yet
        $this->overtime('zara', $this->day(8), ['status' => 'REJECTED']);

        $detail = $this->generate();
        $ali = $this->lineOf($detail, 'ali');
        $ot = $this->components($ali, 'OVERTIME');
        $this->assertCount(1, $ot);
        // Monthly 100000 over the 10080-minute baseline: 100000 x 120 x 1.5 / 10080 = 1785.714... -> 1785.71
        $this->assertSame(['1785.71', 'PROPOSED', 'FULL_RATE', $full, '120 min', $this->emp('omar')], [
            $ot[0]['amount'], $ot[0]['status'], $ot[0]['otRateBasis'], $ot[0]['evidence'], $ot[0]['quantity'], $ot[0]['proposedBy'],
        ]);
        $this->assertArrayNotHasKey('approvedBy', $ot[0]);
        // Proposed overtime never counts until someone other than the preparer approves it.
        $this->assertSame(['100000.00', ['Unapproved component pending']], [$ali['net'], $ali['exceptions']]);

        // Premium only: the minutes are already in the base, so only the 0.5x premium is added (never 1.5x again).
        $fatimaOt = $this->components($this->lineOf($detail, 'fatima'), 'OVERTIME');
        $this->assertSame(['327.38', 'PREMIUM_ONLY', $premium], [$fatimaOt[0]['amount'], $fatimaOt[0]['otRateBasis'], $fatimaOt[0]['evidence']]);

        $usman = $this->lineOf($detail, 'usman');
        $this->assertSame([], $this->components($usman, 'OVERTIME'));
        $this->assertSame(['Overtime awaiting validation (1 request(s) in the period)'], $usman['exceptions']);
        $this->assertSame([], $this->components($this->lineOf($detail, 'zara'), 'OVERTIME'));
    }

    public function test_full_rate_overtime_minutes_are_never_also_charged_as_regular_minutes(): void
    {
        // Hira (600/h) was credited 540 minutes on a 480-minute day; 60 of them are validated full-rate overtime.
        $this->attendance('hira', $this->day(3), 480, 540, ['overtime_minutes' => 60]);
        $this->overtime('hira', $this->day(3), ['approved_minutes' => 60]);
        $hira = $this->lineOf($this->generate(), 'hira');
        $this->assertSame('480 min', $this->components($hira)[0]['quantity']);
        $this->assertSame('4800.00', $this->components($hira)[0]['amount']);
        $this->assertSame('900.00', $this->components($hira, 'OVERTIME')[0]['amount']); // 60 min x 600 x 1.5 / 60
        $this->assertSame(480, $hira['payableMinutes']);
        $this->assertSame(60, PayrollLine::query()->find($hira['id'])->attendance_snapshot['fullRateOvertimeExcludedFromBase']);
    }

    public function test_scheduled_paid_minute_proration_follows_the_compensation_policy(): void
    {
        $policy = DB::table('policy_versions')->where('id', $this->id('pol-comp-1'));
        $policy->update(['config' => json_encode(['proration' => 'SCHEDULED_PAID_MINUTE', 'rounding' => 'HALF_UP', 'currency' => 'PKR'])]);
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-ali'))->update(['effective_to' => $this->day(15)]);
        $this->profile('ali', $this->day(16), null, 'MONTHLY', '120000');
        foreach ([2, 3, 4] as $n) {
            $this->attendance('ali', $this->day($n), 480, 480);
        }
        $this->attendance('ali', $this->day(17), 480, 0, ['status' => 'ABSENT']); // scheduled minutes drive it, not attendance

        $detail = $this->generate();
        $base = $this->components($this->lineOf($detail, 'ali'));
        $this->assertSame(['75000.00', '30000.00'], array_column($base, 'amount')); // 100000 x 1440/1920 and 120000 x 480/1920
        $this->assertSame(['1440/1920 min', '480/1920 min'], array_column($base, 'quantity'));
        $this->assertStringContainsString('scheduled-minute proration', $base[0]['description']);
        // A full period is the full monthly base under either rule.
        $this->assertSame('110000.00', $this->lineOf($detail, 'fatima')['gross']);
    }

    public function test_unresolved_attendance_in_the_period_is_a_blocking_exception(): void
    {
        $this->attendance('zara', $this->day(2), 480, 120, ['status' => 'INCOMPLETE']);
        $this->attendance('zara', $this->day(3), 480, 480, ['provisional' => true]);
        $this->attendance('zara', $this->day(4), 480, 480);
        $zara = $this->lineOf($this->generate(), 'zara');
        $this->assertSame(['Unresolved attendance (2 incomplete or provisional day(s))'], $zara['exceptions']);
        $this->assertSame('150000.00', $zara['net']); // incomplete attendance never becomes a silent monthly deduction
    }

    /** AC08: productivity alone never creates a deduction; missing monitoring never changes pay. */
    public function test_a_low_productivity_score_never_creates_or_changes_a_pay_component(): void
    {
        $score = function (string $value): void {
            $key = ['employee_id' => $this->emp('ali'), 'period_start' => $this->start, 'period_end' => $this->end];
            if (DB::table('score_snapshots')->where($key)->exists()) {
                DB::table('score_snapshots')->where($key)->update(['weighted_score' => $value, 'status' => 'FINAL']);

                return;
            }
            DB::table('score_snapshots')->insert($key + [
                'id' => (string) Str::uuid7(), 'organization_id' => Demo::org(), 'components' => json_encode([]), 'coverage_weight' => '1.00', 'weighted_score' => $value,
                'status' => 'FINAL', 'formula_version' => 1, 'policy_version' => 1, 'computed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $score('4.0');

        $detail = $this->generate();
        $ali = $this->lineOf($detail, 'ali');
        $this->assertSame(['BASE'], array_column($ali['components'], 'category'));
        $this->assertSame(['100000.00', '0.00', '100000.00'], [$ali['gross'], $ali['deductions'], $ali['net']]);
        $this->assertSame(0, PayComponent::query()->whereIn('line_id', array_column($detail['lines'], 'id'))->where('category', 'DEDUCTION')->count());

        // A score that changes later, and a re-evaluation of the run, still leave every line untouched.
        $score('0.0');
        $hash = $detail['run']['inputHash'];
        $after = $this->postApi('/payroll-runs/'.$detail['run']['id'].'/submit-review', [], $this->ifMatch(1))->assertOk()->json();
        $this->assertSame($hash, $after['run']['inputHash']);
        $this->assertSame($ali['components'], $this->lineOf($after, 'ali')['components']);
        $this->assertSame('1445000.00', $after['run']['totals']['net']);

        // There is no code path from scores or monitoring into pay.
        foreach (array_merge(glob(app_path('Domain/Payroll/*.php')), glob(app_path('Http/Controllers/V1/Payroll/*.php'))) as $file) {
            $this->assertDoesNotMatchRegularExpression('/ScoreSnapshot|ScoreEvidence|TrackingSession|ActivityEvent|Screenshot|CoverageGap|IdleLabel|Support\\\\Score/', (string) file_get_contents($file), basename($file));
        }
    }
}
