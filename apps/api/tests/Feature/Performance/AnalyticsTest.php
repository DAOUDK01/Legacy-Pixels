<?php

namespace Tests\Feature\Performance;

use App\Models\Employee;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner analytics: per-employee performance over a date range (analytics.read). */
class AnalyticsTest extends TestCase
{
    private function today(): string
    {
        return Tz::today('Asia/Karachi');
    }

    private function row(array $overview, string $persona): ?array
    {
        return collect($overview['employees'])->firstWhere('id', $this->emp($persona));
    }

    public function test_only_the_owner_and_granted_people_can_read_analytics(): void
    {
        $this->as('ayesha')->getApi('/analytics/overview')->assertOk();
        $this->getApi('/analytics/employees/'.$this->emp('ali'))->assertOk();
        $this->assertContains('analytics.read:organization', $this->getApi('/me/permissions')->json('permissions'));
        $this->assertContains('analytics.read:organization', $this->getApi('/capability-grants')->assertOk()->json('permissions'));

        foreach (['bilal', 'sana', 'omar', 'hamza', 'zara', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/analytics/overview'), 403, 'FORBIDDEN');
            $this->assertApiError($this->getApi('/analytics/employees/'.$this->emp('ali')), 403, 'FORBIDDEN');
        }

        $this->as('ayesha')->postApi('/capability-grants', [
            'userId' => $this->usr('sana'), 'permission' => 'analytics.read:organization', 'validFrom' => now()->toDateString(), 'reason' => 'Quarterly performance review',
        ])->assertOk();
        $this->as('sana')->getApi('/analytics/overview')->assertOk()->assertJsonStructure(['kpis', 'series', 'employees']);
        $this->getApi('/analytics/employees/'.$this->emp('ali'))->assertOk();
    }

    public function test_overview_shape_and_totals_on_the_demo_data(): void
    {
        $o = $this->as('ayesha')->getApi('/analytics/overview')->assertOk()->json();

        $this->assertSame(Tz::addDays($this->today(), -29), $o['range']['from']);
        $this->assertSame($this->today(), $o['range']['to']);
        $this->assertSame(30, $o['range']['days']);
        $this->assertSame('day', $o['range']['bucket']);
        $this->assertSame(Tz::addDays($this->today(), -59), $o['range']['previous']['from']);
        $this->assertSame(Tz::addDays($this->today(), -30), $o['range']['previous']['to']);
        $this->assertCount(30, $o['series']);
        $this->assertSame(['start', 'end', 'tasksCompleted', 'points', 'hoursWorked', 'hoursLogged', 'activeHours', 'onTimeRate', 'avgQuality'], array_keys($o['series'][0]));
        $this->assertTrue($o['trackingAvailable']);

        // Approved in the last 30 days: logo (Ali, 8), wireframes (Fatima, 5), storyboard (Usman, 5) — all on time.
        $this->assertSame(['value' => 3, 'previous' => 2], $o['kpis']['tasksCompleted']);
        $this->assertSame(['value' => 18, 'previous' => 16], $o['kpis']['pointsAccepted']);
        $this->assertSame(100, $o['kpis']['onTimeRate']['value']);
        $this->assertSame(3, array_sum(array_column($o['series'], 'tasksCompleted')));
        $this->assertEquals(18, array_sum(array_column($o['series'], 'points')));
        $this->assertGreaterThan(0, $o['kpis']['hoursWorked']['value']);
        $this->assertGreaterThan(0, $o['kpis']['hoursLogged']['value']);
        $this->assertGreaterThan(0, $o['kpis']['activeHours']['value']);

        // Roster: active employees only (Kamran is suspended, Maryam invited, Nadia is an auditor without an employee record).
        $this->assertSame(10, $o['kpis']['employees']['value']);
        $names = array_column($o['employees'], 'name');
        $this->assertNotContains('Kamran Shah', $names);
        $this->assertNotContains('Maryam Siddiqui', $names);
        $this->assertSame('Ali Hassan', $o['employees'][0]['name']); // most points first

        $ali = $this->row($o, 'ali');
        $this->assertSame('Design', $ali['team']);
        $this->assertSame('Graphic Designer', $ali['title']);
        $this->assertSame('#ea580c', $ali['avatarColor']);
        $this->assertSame(1, $ali['tasksCompleted']);
        $this->assertSame(8, $ali['points']);
        $this->assertSame(100, $ali['onTimeRate']);
        $this->assertEquals(87.5, $ali['avgQuality']);
        $this->assertSame(2, $ali['reviews']);
        $this->assertGreaterThanOrEqual(5, $ali['tasksAssigned']);
        $this->assertGreaterThanOrEqual(1, $ali['tasksOverdue']); // the hero illustration was due yesterday
        $this->assertGreaterThan(0, $ali['presentDays']);
        $this->assertGreaterThan(0, $ali['loggedHours']);
        $this->assertNotNull($ali['score']);
        $this->assertSame('PROVISIONAL', $ali['scoreStatus']);
        $this->assertCount(30, $ali['trend']);
        $this->assertEquals(8, array_sum($ali['trend']));
        $this->assertCount(30, $ali['trends']['hoursWorked']);

        $this->assertSame(['Design', 'Operations', 'Video & Motion'], array_column($o['teams'], 'name'));
    }

    public function test_team_filter_and_weekly_buckets(): void
    {
        $o = $this->as('ayesha')->getApi('/analytics/overview?teamId='.$this->id('team-video'))->assertOk()->json();
        $this->assertEqualsCanonicalizing(['Usman Tariq', 'Hira Aslam'], array_column($o['employees'], 'name'));
        $this->assertSame(5, $o['kpis']['pointsAccepted']['value']);

        $from = Tz::addDays($this->today(), -120);
        $o = $this->getApi("/analytics/overview?from=$from&to=".$this->today())->assertOk()->json();
        $this->assertSame('week', $o['range']['bucket']);
        $this->assertCount(18, $o['series']); // 121 days in 7-day buckets
        $this->assertSame($from, $o['series'][0]['start']);
        $this->assertSame($this->today(), $o['series'][17]['end']);
        $this->assertSame(5, $o['kpis']['tasksCompleted']['value']);
        $this->assertCount(18, $this->row($o, 'ali')['trend']);
    }

    public function test_range_validation(): void
    {
        $this->as('ayesha');
        $cases = [
            'from=2026-02-30' => 'from',
            'from=yesterday' => 'from',
            'from=2026-03-10&to=2026-03-01' => 'to',
            'from=2025-01-01&to=2026-03-01' => 'from',
            'teamId=not-a-team' => 'teamId',
        ];
        foreach ($cases as $query => $field) {
            $this->assertApiError($this->getApi("/analytics/overview?$query"), 400, 'VALIDATION_ERROR')->assertJsonStructure(["fieldErrors" => [$field]]);
            $this->assertApiError($this->getApi('/analytics/employees/'.$this->emp('ali')."?$query"), 400, 'VALIDATION_ERROR');
        }
        // Exactly 366 days is allowed.
        $this->getApi('/analytics/overview?from='.Tz::addDays($this->today(), -365).'&to='.$this->today())->assertOk()->assertJsonPath('range.days', 366);
    }

    public function test_employee_drill_down(): void
    {
        $d = $this->as('ayesha')->getApi('/analytics/employees/'.$this->emp('ali'))->assertOk()->json();

        $this->assertSame('Ali Hassan', $d['employee']['name']);
        $this->assertCount(30, $d['series']);
        $this->assertSame(['value' => 1, 'previous' => 1], $d['kpis']['tasksCompleted']);
        $this->assertSame(['value' => 8, 'previous' => 3], $d['kpis']['pointsAccepted']);

        $logo = collect($d['tasks'])->firstWhere('id', $this->id('tsk-logo'));
        $this->assertSame('Brand Refresh 2026', $logo['project']);
        $this->assertSame('APPROVED', $logo['state']);
        $this->assertTrue($logo['onTime']);
        $this->assertEquals(87.5, $logo['quality']);
        $this->assertNotNull($logo['approvedAt']);
        $hero = collect($d['tasks'])->firstWhere('id', $this->id('tsk-hero'));
        $this->assertTrue($hero['overdue']);
        $this->assertNull($hero['onTime']);
        $this->assertNull(collect($d['tasks'])->firstWhere('id', $this->id('tsk-cat-cover'))); // approved 42 days ago

        $this->assertSame(['APPROVE', 'REQUEST_REVISION'], array_column($d['reviews'], 'decision'));
        $this->assertSame('Zara Khan', $d['reviews'][0]['reviewer']);
        $this->assertSame(['brief' => 90, 'technical' => 85, 'presentation' => 80, 'organization' => 100], $d['reviews'][0]['rubricScores']);

        $this->assertNotEmpty($d['attendance']);
        $this->assertSame(['date', 'status', 'creditedMinutes', 'scheduledMinutes', 'lateMinutes', 'provisional'], array_keys($d['attendance'][0]));
        $this->assertTrue(collect($d['attendance'])->every(fn ($day) => $day['date'] >= $d['range']['from'] && $day['date'] <= $this->today()));

        $this->assertSame(['A', 'O', 'Q', 'D', 'L'], array_column($d['score']['components'], 'key'));
        $this->assertSame('PROVISIONAL', $d['score']['status']);

        $this->assertApiError($this->getApi('/analytics/employees/'.$this->id('emp-nobody')), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/analytics/employees/not-a-uuid'), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/analytics/employees/'.$this->emp('maryam')), 404, 'NOT_FOUND'); // invited
    }

    public function test_tasks_without_a_due_date_are_never_late(): void
    {
        DB::table('tasks')->where('id', $this->id('tsk-wire'))->update(['due_at' => null, 'baseline_due_at' => null]);
        $fatima = $this->row($this->as('ayesha')->getApi('/analytics/overview')->assertOk()->json(), 'fatima');
        $this->assertSame(1, $fatima['tasksCompleted']);
        $this->assertNull($fatima['onTimeRate']);

        // Approved after the due date: late.
        DB::table('tasks')->where('id', $this->id('tsk-logo'))->update(['due_at' => now()->subDays(20)]);
        $o = $this->getApi('/analytics/overview')->json();
        $this->assertSame(0, $this->row($o, 'ali')['onTimeRate']);
        $this->assertEquals(50, $o['kpis']['onTimeRate']['value']); // storyboard on time, logo late, wireframes undated
    }

    public function test_soft_deleted_employees_are_excluded(): void
    {
        Employee::query()->whereKey($this->emp('fatima'))->firstOrFail()->delete();
        $o = $this->as('ayesha')->getApi('/analytics/overview')->assertOk()->json();
        $this->assertNull($this->row($o, 'fatima'));
        $this->assertSame(9, $o['kpis']['employees']['value']);
        $this->assertSame(13, $o['kpis']['pointsAccepted']['value']);
        $this->assertApiError($this->getApi('/analytics/employees/'.$this->emp('fatima')), 404, 'NOT_FOUND');
    }
}
