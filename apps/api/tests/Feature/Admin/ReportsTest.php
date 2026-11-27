<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\ReportCatalog;
use App\Models\AuditEvent;
use App\Models\ExportJob;
use App\Models\Task;
use App\Support\Tz;
use Database\Seeders\Demo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Reports and exports, always inside the caller's authorization scope (specification section 16, AC01, AC10). */
class ReportsTest extends TestCase
{
    private const COLUMNS = [
        'task-status-aging' => ['task', 'project', 'assignee', 'state', 'daysInState', 'due', 'baselineDue', 'overdue'],
        'project-progress' => ['code', 'name', 'manager', 'state', 'tasks', 'done', 'pct', 'pendingReviews', 'plannedEnd'],
        'output-accepted' => ['employee', 'tasks', 'points', 'avgQuality'],
        'review-turnaround' => ['reviewer', 'decisions', 'approvals', 'revisions', 'avgHours', 'pending'],
        'revision-reasons' => ['date', 'task', 'employee', 'reviewer', 'failed', 'feedback'],
        'workload' => ['employee', 'team', 'open', 'points', 'estimateHours', 'overdue', 'blocked'],
        'attendance-summary' => ['employee', 'scheduled', 'present', 'late', 'incomplete', 'leave', 'holiday', 'absent'],
        'leave-ledger' => ['employee', 'type', 'entitlement', 'used', 'reserved', 'balance'],
        'overtime-vs-actual' => ['date', 'employee', 'task', 'requested', 'actual', 'approved', 'status', 'unscheduled'],
        'monitoring-coverage' => ['date', 'employee', 'device', 'active', 'idle', 'paused', 'unknown', 'gaps', 'coverage'],
        'score-components' => ['employee', 'period', 'A', 'O', 'Q', 'D', 'L', 'coverage', 'score', 'status'],
        'payroll-register' => ['period', 'run', 'state', 'employee', 'gross', 'deductions', 'net', 'adjustments'],
        'asset-custody' => ['tag', 'model', 'type', 'state', 'custodian', 'issued', 'acknowledged'],
        'storage-utilization' => ['category', 'gb', 'pct', 'files'],
    ];

    private const OUTSIDE_HAMZAS_TEAM = ['Ayesha Raza', 'Bilal Ahmed', 'Sana Malik', 'Omar Farooq'];

    private function wide(): string
    {
        return 'from='.Tz::addDays(Tz::today('Asia/Karachi'), -100).'&to='.Tz::today('Asia/Karachi');
    }

    private function report(string $key, string $query = ''): array
    {
        return $this->getApi("/reports/$key".($query !== '' ? "?$query" : ''))->assertOk()->json();
    }

    private function row(array $report, string $column, string $value): ?array
    {
        return collect($report['rows'])->firstWhere($column, $value);
    }

    private function attendance(string $persona, int $daysAgo, string $status, array $flags = []): void
    {
        $date = Tz::addDays(Tz::today('Asia/Karachi'), -$daysAgo);
        DB::table('daily_attendance')->where('employee_id', $this->emp($persona))->whereDate('business_date', $date)->delete();
        DB::table('daily_attendance')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'business_date' => $date,
            'status' => $status, 'flags' => json_encode($flags), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /* ------------------------------------------------------------ catalog */

    public function test_catalog_lists_the_fourteen_reports_and_hides_payroll_without_payroll_access(): void
    {
        $owner = $this->as('ayesha')->getApi('/reports')->assertOk()->json('items');
        $this->assertSame(array_keys(self::COLUMNS), array_column($owner, 'key'));
        $this->assertSame(['key' => 'payroll-register', 'title' => 'Payroll register & adjustments', 'description' => 'Lines per run with approved adjustments.', 'group' => 'Payroll', 'requires' => 'payroll.read'], $owner[11]);
        $this->assertCount(14, $this->as('omar')->getApi('/reports')->json('items'));

        foreach (['nadia', 'hamza', 'sana'] as $persona) {
            $keys = array_column($this->as($persona)->getApi('/reports')->assertOk()->json('items'), 'key');
            $this->assertCount(13, $keys);
            $this->assertNotContains('payroll-register', $keys);
        }
        foreach (['ali', 'zara', 'bilal'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/reports'), 403, 'FORBIDDEN');
            $this->assertApiError($this->getApi('/reports/workload'), 403, 'FORBIDDEN');
        }
        // No sales, revenue, margin or profitability reporting exists (explicit exclusion).
        $this->assertSame(0, preg_match('/sales|revenue|margin|profit|pipeline/i', json_encode(ReportCatalog::REPORTS)));
        $this->assertApiError($this->as('ayesha')->getApi('/reports/client-revenue'), 404, 'NOT_FOUND');
    }

    public function test_every_report_returns_its_columns_rows_notes_and_meta(): void
    {
        $this->as('ayesha');
        foreach (self::COLUMNS as $key => $columns) {
            $report = $this->report($key, $this->wide());
            $this->assertSame($key, $report['key']);
            $this->assertSame(ReportCatalog::find($key)['title'], $report['title']);
            $this->assertSame($columns, array_column($report['columns'], 'key'), $key);
            foreach ($report['columns'] as $column) {
                $this->assertNotSame('', $column['label']);
                $this->assertContains($column['align'] ?? 'left', ['left', 'right']);
            }
            $this->assertNotEmpty($report['rows'], "$key has no rows");
            foreach ($report['rows'] as $row) {
                $this->assertSame($columns, array_keys($row), $key);
                foreach ($row as $value) {
                    $this->assertTrue($value === null || is_string($value) || is_int($value) || is_float($value));
                }
            }
            $this->assertIsArray($report['notes']);
            $this->assertSame(['timezone', 'generatedAt', 'dataCutoff', 'policyVersion', 'state'], array_keys($report['meta']));
            $this->assertSame('Asia/Karachi', $report['meta']['timezone']);
            $this->assertSame(3, $report['meta']['policyVersion']);
            $this->assertSame('PROVISIONAL', $report['meta']['state']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $report['meta']['generatedAt']);
            $this->assertSame(0, preg_match('/revenue|margin|profit/i', json_encode($report['columns'])));
        }
    }

    public function test_closed_periods_are_final_and_filters_are_validated(): void
    {
        $this->as('ayesha');
        $today = Tz::today('Asia/Karachi');
        $closed = 'from='.Tz::addDays($today, -40).'&to='.Tz::addDays($today, -10);
        $this->assertSame('FINAL', $this->report('output-accepted', $closed)['meta']['state']);
        $this->assertSame('FINAL', $this->report('leave-ledger', $closed)['meta']['state']);
        // Live snapshots are always provisional.
        $this->assertSame('PROVISIONAL', $this->report('workload', $closed)['meta']['state']);
        $this->assertSame('PROVISIONAL', $this->report('task-status-aging', $closed)['meta']['state']);

        $this->assertApiError($this->getApi('/reports/workload?from=01-02-2026'), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['from']]);
        $this->assertApiError($this->getApi("/reports/workload?from=$today&to=".Tz::addDays($today, -3)), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->getApi('/reports/workload?employee=1%20OR%201=1'), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->getApi('/reports/workload?status=in%20progress;'), 400, 'VALIDATION_ERROR');
        // Blank filters (as the portal sends them) mean "all visible".
        $this->report('workload', 'team=&project=&employee=&status=');
    }

    /* ------------------------------------------------------------ delivery */

    public function test_delivery_reports_are_computed_from_tasks_reviews_and_credits(): void
    {
        $this->as('ayesha');
        $aging = $this->report('task-status-aging');
        $states = array_unique(array_column($aging['rows'], 'state'));
        $this->assertNotContains('COMPLETED', $states);
        $this->assertNotContains('CANCELLED', $states);
        $hero = $this->row($aging, 'task', 'Hero illustration');
        $this->assertSame(['WEB-2026', 'Ali Hassan', 'ASSIGNED', 'Yes'], [$hero['project'], $hero['assignee'], $hero['state'], $hero['overdue']]);
        $this->assertSame(Tz::addDays(Tz::today('Asia/Karachi'), -1), $hero['due']);
        $this->assertIsInt($hero['daysInState']);
        $this->assertSame('No', $this->row($aging, 'task', 'Homepage design')['overdue']); // submitted work is not overdue
        $this->assertSame('—', $this->row($aging, 'task', 'Accessibility review of components')['assignee']);
        $blocked = $this->report('task-status-aging', 'status=BLOCKED');
        $this->assertSame(['Mobile layouts for inner pages'], array_column($blocked['rows'], 'task'));
        $brandOnly = $this->report('task-status-aging', 'project='.$this->id('prj-brand'));
        $this->assertSame(['BRAND-REFRESH'], array_values(array_unique(array_column($brandOnly['rows'], 'project'))));

        $progress = $this->report('project-progress');
        $this->assertCount(5, $progress['rows']);
        $brand = $this->row($progress, 'code', 'BRAND-REFRESH');
        $this->assertSame(['Hamza Qureshi', 'ACTIVE', 5, 1, 20, 1], [$brand['manager'], $brand['state'], $brand['tasks'], $brand['done'], $brand['pct'], $brand['pendingReviews']]);
        $this->assertSame(100, $this->row($progress, 'code', 'CAT-2026')['pct']);
        $this->assertSame(['VID-Q4'], array_column($this->report('project-progress', 'status=ON_HOLD')['rows'], 'code'));

        $output = $this->report('output-accepted');
        $this->assertSame(['employee' => 'Ali Hassan', 'tasks' => 1, 'points' => 8, 'avgQuality' => 87.5], $this->row($output, 'employee', 'Ali Hassan'));
        $this->assertSame(['employee' => 'Fatima Noor', 'tasks' => 1, 'points' => 5, 'avgQuality' => 86], $this->row($output, 'employee', 'Fatima Noor'));
        $this->assertNull($this->row($output, 'employee', 'Hira Aslam')); // nothing accepted in the period
        $this->assertSame(['Output is counted once per accepted task baseline; uploads and revision counts are not output.'], $output['notes']);
        $longer = $this->report('output-accepted', $this->wide());
        $this->assertSame(['tasks' => 2, 'points' => 11], array_intersect_key($this->row($longer, 'employee', 'Ali Hassan'), ['tasks' => 1, 'points' => 1]));
        // With an employee filter the row is shown even when it is empty.
        $this->assertSame([['employee' => 'Hira Aslam', 'tasks' => 0, 'points' => 0, 'avgQuality' => null]], $this->report('output-accepted', 'employee='.$this->emp('hira'))['rows']);

        $turnaround = $this->report('review-turnaround');
        $zara = $this->row($turnaround, 'reviewer', 'Zara Khan');
        $this->assertSame([5, 3, 2, 2], [$zara['decisions'], $zara['approvals'], $zara['revisions'], $zara['pending']]);
        $this->assertGreaterThan(0, $zara['avgHours']);

        $revisions = $this->report('revision-reasons');
        $this->assertCount(2, $revisions['rows']);
        $logo = $this->row($revisions, 'task', 'Primary logo refinement');
        $this->assertSame(['Ali Hassan', 'Zara Khan', 'SVG + PNG exports at 3 sizes; Single-colour variant'], [$logo['employee'], $logo['reviewer'], $logo['failed']]);
        $this->assertSame(Tz::addDays(Tz::today('Asia/Karachi'), -8), $logo['date']);

        $workload = $this->report('workload');
        $ali = $this->row($workload, 'employee', 'Ali Hassan');
        $this->assertSame(['employee' => 'Ali Hassan', 'team' => 'Design', 'open' => 5, 'points' => 39, 'estimateHours' => 74, 'overdue' => 1, 'blocked' => 1], $ali);
        $this->assertNull($this->row($workload, 'employee', 'Kamran Shah')); // suspended
        $this->assertSame(['Ali Hassan'], array_column($this->report('workload', 'employee='.$this->emp('ali'))['rows'], 'employee'));
        $this->assertEqualsCanonicalizing(['Usman Tariq', 'Hira Aslam'], array_column($this->report('workload', 'team='.$this->id('team-video'))['rows'], 'employee'));
    }

    /* ------------------------------------------------------------ workforce */

    public function test_attendance_summary_is_read_from_daily_attendance(): void
    {
        DB::table('daily_attendance')->where('employee_id', $this->emp('ali'))->delete();
        $this->attendance('ali', 9, 'PRESENT');
        $this->attendance('ali', 8, 'LATE', ['Late by 22m (grace 10m)']);
        $this->attendance('ali', 7, 'INCOMPLETE', ['Late by 12m (grace 10m)', 'Missing checkout — auto-closed at shift end + 2h (provisional, review required)']);
        $this->attendance('ali', 6, 'LEAVE', ['Approved leave']);
        $this->attendance('ali', 5, 'HOLIDAY', ['Company wellbeing day']);
        $this->attendance('ali', 4, 'ABSENT');
        $this->attendance('ali', 3, 'UNKNOWN', ['No check-in yet']);
        $this->attendance('ali', 2, 'OFF');
        $this->attendance('ali', 45, 'PRESENT'); // outside the default period

        $report = $this->as('sana')->report('attendance-summary');
        $this->assertSame(['employee' => 'Ali Hassan', 'scheduled' => 7, 'present' => 3, 'late' => 2, 'incomplete' => 1, 'leave' => 1, 'holiday' => 1, 'absent' => 2],
            $this->row($report, 'employee', 'Ali Hassan'));
        $this->assertStringContainsString('reviewed by a person', $report['notes'][0]);
        $this->assertSame(8, $this->row($this->report('attendance-summary', $this->wide()), 'employee', 'Ali Hassan')['scheduled']);
        // Future dates never count, whatever the requested end date.
        $future = 'from='.Tz::addDays(Tz::today('Asia/Karachi'), -9).'&to='.Tz::addDays(Tz::today('Asia/Karachi'), 30);
        $this->assertSame(7, $this->row($this->report('attendance-summary', $future), 'employee', 'Ali Hassan')['scheduled']);
    }

    public function test_leave_ledger_and_overtime_reports(): void
    {
        $this->as('sana');
        $ledger = $this->report('leave-ledger');
        $fatima = collect($ledger['rows'])->first(fn ($r) => $r['employee'] === 'Fatima Noor' && $r['type'] === 'Annual leave');
        $this->assertSame(22, $fatima['entitlement']);
        $this->assertSame(5, $fatima['reserved']);
        $this->assertEqualsWithDelta($fatima['entitlement'] - $fatima['used'] - $fatima['reserved'], $fatima['balance'], 0.001);
        $sick = collect($ledger['rows'])->first(fn ($r) => $r['employee'] === 'Ali Hassan' && $r['type'] === 'Sick leave');
        $this->assertSame(['entitlement' => 8, 'used' => 0, 'reserved' => 0, 'balance' => 8], array_slice($sick, 2));

        $overtime = $this->report('overtime-vs-actual');
        $this->assertCount(3, $overtime['rows']); // the future request is outside the period
        $ot1 = $this->row($overtime, 'status', 'PAYROLL_VALIDATED');
        $this->assertSame(['Ali Hassan', 'Primary logo refinement', 120, 125, 120, 'No'], [$ot1['employee'], $ot1['task'], $ot1['requested'], $ot1['actual'], $ot1['approved'], $ot1['unscheduled']]);
        $flagged = $this->row($overtime, 'status', 'FLAGGED');
        $this->assertSame([0, 95, null, 'Yes'], [$flagged['requested'], $flagged['actual'], $flagged['approved'], $flagged['unscheduled']]);
        $this->assertSame(['FLAGGED'], array_column($this->report('overtime-vs-actual', 'status=FLAGGED')['rows'], 'status'));
        $this->assertSame(['Fatima Noor'], array_column($this->report('overtime-vs-actual', 'project='.$this->id('prj-brand').'&employee='.$this->emp('fatima'))['rows'], 'employee'));
    }

    /* ------------------------------------------------------------ restricted reports */

    public function test_monitoring_and_score_reports_need_their_own_permission(): void
    {
        $coverage = $this->as('sana')->report('monitoring-coverage');
        $this->assertNotEmpty($coverage['rows']);
        $this->assertEmpty(array_diff(array_column($coverage['rows'], 'employee'), ['Ali Hassan', 'Fatima Noor', 'Usman Tariq']));
        $gap = collect($coverage['rows'])->first(fn ($r) => $r['gaps'] > 0);
        $this->assertSame(['Ali Hassan', 'LP-WS-07', 18, 1], [$gap['employee'], $gap['device'], $gap['unknown'], $gap['gaps']]);
        $this->assertLessThan(100, $gap['coverage']);
        $this->assertStringContainsString('No screenshots or URLs appear in reports.', $coverage['notes'][0]);
        $this->assertStringNotContainsStringIgnoringCase('figma', json_encode($coverage));

        $this->assertApiError($this->as('nadia')->getApi('/reports/monitoring-coverage'), 403, 'FORBIDDEN');
        $this->assertApiError($this->getApi('/reports/score-components'), 403, 'FORBIDDEN');
        $this->assertSame([], $this->as('sana')->report('score-components', $this->wide())['rows']); // HR holds score.read only for herself

        $scores = $this->as('ayesha')->report('score-components', $this->wide());
        $this->assertCount(8, $scores['rows']);
        $ali = collect($scores['rows'])->first(fn ($r) => $r['employee'] === 'Ali Hassan' && $r['status'] === 'FINAL');
        $this->assertSame([90, 80, 85, 100, 95, '100%', 88], [$ali['A'], $ali['O'], $ali['Q'], $ali['D'], $ali['L'], $ali['coverage'], $ali['score']]);
        $hira = $this->row($scores, 'employee', 'Hira Aslam');
        $this->assertSame(['N/A', 'N/A', 'N/A', '35%'], [$hira['O'], $hira['Q'], $hira['D'], $hira['coverage']]);
        $this->assertSame(['DISPUTED'], array_column($this->report('score-components', $this->wide().'&status=DISPUTED')['rows'], 'status'));

        // A payroll officer holds score.read only for themselves: no one else's score appears.
        $this->assertSame([], $this->as('omar')->report('score-components', $this->wide())['rows']);
    }

    public function test_payroll_register_requires_payroll_read_and_access_is_logged(): void
    {
        foreach (['nadia', 'hamza', 'sana'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/reports/payroll-register'), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi('/reports/exports', ['key' => 'payroll-register', 'format' => 'CSV']), 403, 'FORBIDDEN');
        }
        $this->assertSame(0, ExportJob::query()->withoutGlobalScopes()->count());

        $register = $this->as('omar')->report('payroll-register', $this->wide());
        $this->assertCount(20, $register['rows']);
        $ali = collect($register['rows'])->first(fn ($r) => $r['employee'] === 'Ali Hassan' && $r['state'] === 'UNDER_REVIEW');
        $this->assertSame(['r1', '107500.00', '1000.00', '106500.00', 'BONUS: 5000.00; OVERTIME: 2500.00; DEDUCTION: 1000.00'],
            [$ali['run'], $ali['gross'], $ali['deductions'], $ali['net'], $ali['adjustments']]);
        // Proposed (unapproved) components are not listed as approved adjustments.
        $this->assertSame('—', collect($register['rows'])->first(fn ($r) => $r['employee'] === 'Fatima Noor' && $r['state'] === 'UNDER_REVIEW')['adjustments']);
        $this->assertSame(['PAID'], array_values(array_unique(array_column($this->report('payroll-register', $this->wide().'&status=PAID')['rows'], 'state'))));
        $this->assertCount(2, $this->report('payroll-register', $this->wide().'&employee='.$this->emp('ali'))['rows']);

        $reads = AuditEvent::query()->withoutGlobalScopes()->where('action', 'report.read')->where('target_id', 'payroll-register')->get();
        $this->assertCount(3, $reads);
        $this->assertSame($this->usr('omar'), $reads[0]->actor_id);
    }

    public function test_asset_custody_and_storage_utilization(): void
    {
        $assets = $this->as('ayesha')->report('asset-custody');
        $this->assertCount(10, $assets['rows']);
        $this->assertSame(['tag' => 'LP-LAP-003', 'model' => 'HP ZBook Studio G10', 'type' => 'Laptop', 'state' => 'ASSIGNED', 'custodian' => 'Usman Tariq', 'acknowledged' => 'No'],
            array_diff_key($this->row($assets, 'tag', 'LP-LAP-003'), ['issued' => 1]));
        $this->assertSame(['—', '—', '—'], array_values(array_intersect_key($this->row($assets, 'tag', 'LP-CAM-030'), ['custodian' => 1, 'issued' => 1, 'acknowledged' => 1])));
        $this->assertEqualsCanonicalizing(['LP-MON-011', 'LP-CAM-030'], array_column($this->report('asset-custody', 'status=AVAILABLE')['rows'], 'tag'));
        $this->assertEqualsCanonicalizing(['LP-LAP-001', 'LP-MON-010'], array_column($this->report('asset-custody', 'employee='.$this->emp('ali'))['rows'], 'tag'));

        $storage = $this->report('storage-utilization');
        $this->assertContains('PROJECT_OUTPUT', array_column($storage['rows'], 'category'));
        $this->assertStringStartsWith('Pool: 2 TB. Used ', $storage['notes'][0]);
        $this->assertStringEndsWith('Alerts at 70%, 85% and 95%.', $storage['notes'][0]);
        $health = $this->getApi('/admin/media-health')->json();
        $this->assertSame(count($health['byCategory']), count($storage['rows']));

        // Storage is an organization-level report; a team manager cannot open it.
        $this->assertApiError($this->as('hamza')->getApi('/reports/storage-utilization'), 403, 'FORBIDDEN');
        $this->as('nadia')->getApi('/reports/storage-utilization')->assertOk();
    }

    /* ------------------------------------------------------------ manager scope (AC01) */

    public function test_managers_reports_are_limited_to_their_team(): void
    {
        $this->as('hamza');
        foreach (['workload', 'attendance-summary', 'leave-ledger', 'output-accepted', 'overtime-vs-actual', 'monitoring-coverage', 'score-components', 'asset-custody', 'task-status-aging', 'revision-reasons'] as $key) {
            $json = json_encode($this->report($key, $this->wide()), JSON_UNESCAPED_UNICODE);
            foreach (self::OUTSIDE_HAMZAS_TEAM as $name) {
                $this->assertStringNotContainsString($name, $json, "$key reveals $name to a team manager");
            }
        }
        $team = array_column($this->report('workload')['rows'], 'employee');
        $this->assertEqualsCanonicalizing(['Hamza Qureshi', 'Zara Khan', 'Ali Hassan', 'Fatima Noor', 'Usman Tariq', 'Hira Aslam'], $team);
        $ownerView = array_column($this->as('ayesha')->report('workload')['rows'], 'employee');
        $this->assertCount(10, $ownerView);

        // Filtering by a person, team or project outside the scope yields nothing — not their data, not an error.
        $this->as('hamza');
        foreach (['workload', 'leave-ledger', 'attendance-summary', 'output-accepted', 'asset-custody', 'task-status-aging', 'project-progress'] as $key) {
            $this->assertSame([], $this->report($key, 'employee='.$this->emp('omar'))['rows'], $key);
        }
        $this->assertSame([], $this->report('workload', 'team='.$this->id('team-ops'))['rows']);
        $this->assertSame([], $this->report('leave-ledger', 'employee='.$this->id('guessed-id'))['rows']);

        // Assets: only those held by the team; unassigned stock is an organization view.
        $tags = array_column($this->report('asset-custody')['rows'], 'tag');
        $this->assertEqualsCanonicalizing(['LP-LAP-001', 'LP-LAP-002', 'LP-LAP-003', 'LP-LAP-004', 'LP-MON-010', 'LP-TAB-020'], $tags);
    }

    public function test_people_outside_the_scope_are_shown_as_restricted_never_by_name(): void
    {
        // Sana (outside Hamza's team) manages a project and reviews a task that Hamza can see.
        DB::table('projects')->where('id', $this->id('prj-social'))->update(['manager_id' => $this->emp('sana')]);
        DB::table('project_members')->insert(['id' => (string) Str::uuid(), 'organization_id' => Demo::org(), 'project_id' => $this->id('prj-social'),
            'employee_id' => $this->emp('ali'), 'project_role' => 'MEMBER', 'effective_from' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('review_decisions')->where('id', $this->id('rev-icons-1'))->update(['reviewer_id' => $this->emp('sana')]);

        $this->as('hamza');
        $social = $this->row($this->report('project-progress'), 'code', 'SOC-DEC');
        $this->assertSame('Restricted', $social['manager']);
        $icons = $this->row($this->report('revision-reasons'), 'task', 'Icon set (48 icons)');
        $this->assertSame(['Fatima Noor', 'Restricted'], [$icons['employee'], $icons['reviewer']]);
        $this->assertNotContains('Sana Malik', array_column($this->report('review-turnaround')['rows'], 'reviewer'));

        $this->as('ayesha');
        $this->assertSame('Sana Malik', $this->row($this->report('project-progress'), 'code', 'SOC-DEC')['manager']);
        $this->assertContains('Sana Malik', array_column($this->report('review-turnaround')['rows'], 'reviewer'));
    }

    /* ------------------------------------------------------------ exports */

    public function test_csv_export_matches_the_screen_is_recorded_and_audited(): void
    {
        $this->as('hamza');
        $screen = $this->report('workload', 'team='.$this->id('team-design'));
        $export = $this->postApi('/reports/exports', ['key' => 'workload', 'format' => 'CSV',
            'filters' => ['from' => '', 'to' => '', 'team' => $this->id('team-design'), 'project' => '', 'employee' => '', 'status' => '']])->assertOk();
        $export->assertJsonStructure(['id', 'filename', 'format', 'csv', 'expiresAt'])->assertJsonPath('format', 'CSV')->assertJsonMissingPath('pdfBase64');
        $this->assertMatchesRegularExpression('/^workload-\d{12}\.csv$/', $export->json('filename'));

        $lines = explode("\r\n", rtrim($export->json('csv'), "\r\n"));
        $this->assertSame('Employee,Team,Open tasks,Open points,Estimated hours,Overdue,Blocked', $lines[0]);
        $this->assertCount(count($screen['rows']) + 1, $lines);
        $this->assertSame(array_column($screen['rows'], 'employee'), array_map(static fn ($l) => explode(',', $l)[0], array_slice($lines, 1)));
        foreach (self::OUTSIDE_HAMZAS_TEAM as $name) {
            $this->assertStringNotContainsString($name, $export->json('csv'));
        }

        $job = ExportJob::query()->withoutGlobalScopes()->findOrFail($export->json('id'));
        $this->assertSame(['report', 'workload', 'CSV', $this->usr('hamza'), count($screen['rows'])], [$job->kind, $job->key, $job->format, $job->requested_by, $job->row_count]);
        $this->assertSame($this->id('team-design'), $job->filters['team']);
        $this->assertEqualsWithDelta(24 * 3600, now()->diffInSeconds($job->expires_at), 5);
        $this->assertSame($job->expires_at->format('Y-m-d\TH:i:s.v\Z'), $export->json('expiresAt'));

        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'report.export')->where('target_id', 'workload')->first();
        $this->assertSame($this->usr('hamza'), $audit->actor_id);
        $this->assertSame(['CSV', count($screen['rows']), $this->id('team-design')], [$audit->change['after']['format'], $audit->change['after']['rows'], $audit->change['after']['filters']['team']]);

        // An export outside the manager's scope is as empty as the screen.
        $outside = $this->postApi('/reports/exports', ['key' => 'leave-ledger', 'filters' => ['employee' => $this->emp('ayesha')]])->assertOk();
        $this->assertSame("Employee,Leave type,Entitlement + carryover (days),Used (days),Reserved (days),Balance (days)\r\n", $outside->json('csv'));
    }

    public function test_csv_export_neutralizes_formula_injection(): void
    {
        Task::query()->withoutGlobalScopes()->whereKey($this->id('tsk-hero'))->update(['title' => '=HYPERLINK("http://evil.test","Click")']);
        Task::query()->withoutGlobalScopes()->whereKey($this->id('tsk-stationery'))->update(['title' => '@SUM(1+1)']);
        Task::query()->withoutGlobalScopes()->whereKey($this->id('tsk-icons'))->update(['title' => "+cmd|' /C calc'!A0"]);

        $csv = $this->as('ayesha')->postApi('/reports/exports', ['key' => 'task-status-aging', 'format' => 'CSV'])->assertOk()->json('csv');
        $this->assertStringContainsString("\r\n\"'=HYPERLINK(\"\"http://evil.test\"\",\"\"Click\"\")\",WEB-2026,", $csv);
        $this->assertStringContainsString("\r\n\"'@SUM(1+1)\",BRAND-REFRESH,", $csv);
        $this->assertStringContainsString("\r\n\"'+cmd|' /C calc'!A0\",BRAND-REFRESH,", $csv);
        // No data cell starts with a formula operator.
        foreach (array_slice(explode("\r\n", rtrim($csv, "\r\n")), 1) as $line) {
            foreach (str_getcsv($line, ',', '"', '') as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', $cell);
            }
        }
    }

    public function test_pdf_export_uses_the_same_scope_and_carries_metadata_and_watermark(): void
    {
        $response = $this->as('nadia')->postApi('/reports/exports', ['key' => 'asset-custody', 'format' => 'PDF', 'filters' => ['status' => 'ASSIGNED']])->assertOk();
        $response->assertJsonPath('format', 'PDF')->assertJsonMissingPath('csv');
        $this->assertMatchesRegularExpression('/^asset-custody-\d{12}\.pdf$/', $response->json('filename'));
        $pdf = base64_decode($response->json('pdfBase64'), true);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith('%%EOF', rtrim($pdf));
        $this->assertStringContainsString('(Asset custody)', $pdf);
        $this->assertStringContainsString('Timezone Asia/Karachi | Generated ', $pdf);
        $this->assertStringContainsString('| Policy v3 | PROVISIONAL', $pdf);
        $this->assertStringContainsString('Exported by Nadia Iqbal', $pdf);
        $this->assertStringContainsString('Export '.substr($response->json('id'), 0, 8), $pdf);
        $this->assertStringContainsString('Page 1 of 1', $pdf);
        $this->assertStringContainsString('status: ASSIGNED', $pdf);
        $this->assertStringContainsString('LP-LAP-001', $pdf);
        $this->assertStringNotContainsString('LP-CAM-030', $pdf); // filtered out on screen, so not in the PDF either
        $this->assertStringContainsString('shown as Restricted. Download link expires in 24 hours.', $pdf);
        preg_match('/startxref\n(\d+)/', $pdf, $m);
        $this->assertSame('xref', substr($pdf, (int) $m[1], 4));

        $this->assertSame('PDF', ExportJob::query()->withoutGlobalScopes()->findOrFail($response->json('id'))->format);
        $this->assertTrue(AuditEvent::query()->withoutGlobalScopes()->where('action', 'report.export')->where('actor_id', $this->usr('nadia'))->exists());

        // A manager's PDF contains no one outside the team.
        $managerPdf = base64_decode($this->as('hamza')->postApi('/reports/exports', ['key' => 'leave-ledger', 'format' => 'PDF'])->assertOk()->json('pdfBase64'));
        $this->assertStringContainsString('Ali Hassan', $managerPdf);
        foreach (self::OUTSIDE_HAMZAS_TEAM as $name) {
            $this->assertStringNotContainsString($name, $managerPdf);
        }
    }

    public function test_export_permissions_unknown_reports_and_rate_limit(): void
    {
        foreach (['ali', 'zara', 'bilal'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/reports/exports', ['key' => 'workload', 'format' => 'CSV']), 403, 'FORBIDDEN');
        }
        $this->as('nadia');
        $this->assertApiError($this->postApi('/reports/exports', ['key' => 'client-revenue']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/reports/exports', ['format' => 'CSV']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/reports/exports', ['key' => 'monitoring-coverage']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi('/reports/exports', ['key' => 'workload', 'filters' => ['from' => 'nonsense']]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/reports/exports', ['key' => 'workload', 'columns' => ['salary']]), 400, 'VALIDATION_ERROR');
        $this->assertSame(0, ExportJob::query()->withoutGlobalScopes()->count());

        // Exports are rate limited separately from ordinary API traffic.
        config(['portal.rate_limits.exports' => 2]);
        $this->as('sana');
        $this->postApi('/reports/exports', ['key' => 'workload'])->assertOk();
        $this->postApi('/reports/exports', ['key' => 'workload'])->assertOk();
        $limited = $this->postApi('/reports/exports', ['key' => 'workload']);
        $this->assertApiError($limited, 429, 'RATE_LIMITED');
        $limited->assertHeader('Retry-After');
        $this->getApi('/reports/workload')->assertOk();
    }
}
