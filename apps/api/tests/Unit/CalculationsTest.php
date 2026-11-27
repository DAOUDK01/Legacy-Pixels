<?php

namespace Tests\Unit;

use App\Support\Money;
use App\Support\Rubric;
use App\Support\Score;
use PHPUnit\Framework\TestCase;

/** Normative arithmetic from the specification (sections 13, 14, 24; AC07, AC08). */
class CalculationsTest extends TestCase
{
    public function test_rubric_example_is_87_50(): void
    {
        $this->assertSame('87.50', Rubric::weightedQuality(['brief' => 90, 'technical' => 85, 'presentation' => 80, 'organization' => 100]));
    }

    public function test_rubric_requires_comments_below_60_and_integer_scores(): void
    {
        $errors = Rubric::commentErrors(['brief' => 59, 'technical' => 60, 'presentation' => 90, 'organization' => 90], []);
        $this->assertSame(['comments.brief'], array_keys($errors));
        $this->assertArrayHasKey('scores.brief', Rubric::scoreErrors(['brief' => 101, 'technical' => 60, 'presentation' => 90, 'organization' => 90]));
        $this->assertSame([], Rubric::scoreErrors(['brief' => 0, 'technical' => 100, 'presentation' => 90, 'organization' => 90]));
    }

    public function test_productivity_example_is_88(): void
    {
        $r = Score::productivity(['A' => 90, 'O' => 80, 'Q' => 85, 'D' => 100, 'L' => 95]);
        $this->assertSame(88.0, $r['score']);
        $this->assertTrue($r['comparable']);
        $this->assertSame(1.0, (float) $r['coverageWeight']);
    }

    public function test_not_applicable_components_are_excluded_and_flagged(): void
    {
        $r = Score::productivity(['A' => 100, 'O' => null, 'Q' => null, 'D' => null, 'L' => 50]);
        $this->assertSame(0.35, $r['coverageWeight']);
        $this->assertFalse($r['comparable']);
        $this->assertSame(85.7, $r['score']);

        $none = Score::productivity(['A' => null, 'O' => null, 'Q' => null, 'D' => null, 'L' => null]);
        $this->assertNull($none['score']);
    }

    public function test_zero_denominators_and_zero_point_tasks(): void
    {
        $this->assertNull(Score::ratio100(5, 0));
        $this->assertSame(100.0, Score::ratio100(12, 10)); // overtime cannot inflate above 100
        $this->assertSame(90.0, Score::quality([['points' => 0, 'quality' => 10], ['points' => 4, 'quality' => 90]]));
        $this->assertNull(Score::quality([['points' => 0, 'quality' => 10]]));
    }

    public function test_payroll_example_is_106500(): void
    {
        $line = Money::line([
            ['category' => 'BASE', 'amount' => '100000', 'status' => 'APPROVED'],
            ['category' => 'BONUS', 'amount' => '5000', 'status' => 'APPROVED'],
            ['category' => 'OVERTIME', 'amount' => '2500', 'status' => 'APPROVED'],
            ['category' => 'DEDUCTION', 'amount' => '1000', 'status' => 'APPROVED'],
        ]);
        $this->assertSame('106500.00', $line['net']);
        $this->assertFalse($line['negative']);
    }

    public function test_only_approved_components_count_and_negative_net_is_flagged(): void
    {
        $line = Money::line([
            ['category' => 'BASE', 'amount' => '100', 'status' => 'APPROVED'],
            ['category' => 'BONUS', 'amount' => '999', 'status' => 'PROPOSED'],
            ['category' => 'DEDUCTION', 'amount' => '150', 'status' => 'APPROVED'],
        ]);
        $this->assertSame('-50.00', $line['net']);
        $this->assertTrue($line['negative']);
    }

    public function test_money_is_fixed_precision_with_half_up_rounding(): void
    {
        $this->assertSame('0.3000', Money::add('0.1', '0.2'));
        $this->assertSame('1234.57', Money::fixed('1234.565'));
        $this->assertSame('-1234.57', Money::fixed('-1234.565'));
        $this->assertSame('96000.0000', Money::mul('600', '160'));
        // Each displayed component is rounded before summing.
        $line = Money::line([
            ['category' => 'BASE', 'amount' => '10.005', 'status' => 'APPROVED'],
            ['category' => 'BONUS', 'amount' => '10.005', 'status' => 'APPROVED'],
        ]);
        $this->assertSame('20.02', $line['gross']);
    }
}
