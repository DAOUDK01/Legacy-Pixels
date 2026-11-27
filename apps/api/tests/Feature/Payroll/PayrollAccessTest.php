<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditEvent;

/** Who may read payroll, compensation and payslips (specification sections 3, 14; AC01, AC08). */
class PayrollAccessTest extends PayrollTestCase
{
    public function test_payroll_routes_require_a_session(): void
    {
        $this->assertApiError($this->getApi('/payroll/periods'), 401, 'AUTH_REQUIRED');
        $this->assertApiError($this->getApi('/me/payslips'), 401, 'AUTH_REQUIRED');
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => $this->id('pp-0')]), 401, 'AUTH_REQUIRED');
    }

    public function test_administrator_without_sensitive_grants_cannot_read_or_change_payroll(): void
    {
        $run = $this->id('run-1');
        $line = $this->lineId('ali');
        foreach (['bilal', 'sana', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->as($persona);
            foreach (['/payroll/periods', '/payroll-runs', "/payroll-runs/$run", "/payroll-lines/$line", '/compensation'] as $path) {
                $this->assertApiError($this->getApi($path), 403, 'FORBIDDEN');
            }
            $posts = [
                '/payroll-runs' => ['periodId' => $this->id('pp-0')],
                "/payroll-runs/$run/submit-review" => [],
                "/payroll-runs/$run/owner-exception" => ['employeeId' => $this->emp('ayesha'), 'reason' => self::OWNER_NOTE],
                "/payroll-runs/$run/approve" => $this->approvalBody(),
                "/payroll-runs/$run/exports" => [],
                "/payroll-runs/$run/mark-paid" => ['paymentReference' => 'BANK-1', 'paidDate' => '2026-01-05'],
                "/payroll-runs/$run/reopen" => ['reason' => 'Reopen because of a correction'],
                "/payroll-lines/$line/components" => ['category' => 'BONUS', 'amount' => '100', 'description' => 'x', 'evidence' => 'y'],
                '/payroll-components/'.$this->componentId('fatima', 1).'/decision' => ['decision' => 'APPROVE'],
            ];
            foreach ($posts as $path => $body) {
                $this->assertApiError($this->postApi($path, $body, $this->ifMatch(3)), 403, 'FORBIDDEN');
            }
        }
        $this->assertSame(3, $this->payrollRun()->version);
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);
    }

    public function test_guessed_ids_are_not_found(): void
    {
        $this->as('omar');
        $unknown = '0190aaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee';
        $this->assertApiError($this->getApi("/payroll-runs/$unknown"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/payroll-runs/not-a-uuid'), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/payroll-lines/$unknown"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/payslips/$unknown"), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/payroll-lines/$unknown/components", ['category' => 'BONUS', 'amount' => '1', 'description' => 'x', 'evidence' => 'y']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('ayesha')->postApi("/payroll-components/$unknown/decision", ['decision' => 'APPROVE']), 404, 'NOT_FOUND');
    }

    public function test_periods_list_newest_first_with_their_runs(): void
    {
        $response = $this->as('omar')->getApi('/payroll/periods')->assertOk();
        $this->assertSame([$this->id('pp-0'), $this->id('pp-1'), $this->id('pp-2')], array_column($response->json(), 'id'));
        $response->assertJsonPath('0.state', 'OPEN')->assertJsonPath('0.runs', [])
            ->assertJsonPath('1.runs.0.id', $this->id('run-1'))->assertJsonPath('1.runs.0.state', 'UNDER_REVIEW')
            ->assertJsonPath('2.state', 'CLOSED')->assertJsonPath('2.runs.0.state', 'PAID')
            ->assertJsonPath('2.runs.0.paymentReference', 'BANK-BATCH-0925')
            ->assertJsonPath('2.runs.0.approvals.0.id', $this->id('appr-2'))
            ->assertJsonPath('2.runs.0.exports.0.format', 'CSV');
        $response->assertJsonStructure(['*' => ['id', 'label', 'start', 'end', 'timezone', 'currency', 'state', 'runs']]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_runs_list_filters_by_period(): void
    {
        $all = $this->as('ayesha')->getApi('/payroll-runs')->assertOk();
        $this->assertSame([$this->id('run-1'), $this->id('run-2')], array_column($all->json('items'), 'id'));
        $one = $this->getApi('/payroll-runs?periodId='.$this->id('pp-2'))->assertOk();
        $this->assertSame([$this->id('run-2')], array_column($one->json('items'), 'id'));
        $this->assertSame([], $this->getApi('/payroll-runs?periodId='.$this->id('pp-0'))->json('items'));
        $paged = $this->getApi('/payroll-runs?limit=1')->assertOk();
        $this->assertCount(1, $paged->json('items'));
        $this->assertNotEmpty($paged->json('nextCursor'));
    }

    public function test_run_detail_shows_register_exceptions_and_permissions_and_is_audited(): void
    {
        $run = $this->id('run-1');
        $payroll = $this->as('omar')->getApi("/payroll-runs/$run")->assertOk();
        $payroll->assertJsonPath('run.id', $run)->assertJsonPath('run.state', 'UNDER_REVIEW')->assertJsonPath('run.version', 3)
            ->assertJsonPath('run.preparedBy', $this->emp('omar'))->assertJsonPath('run.totals.currency', 'PKR')->assertJsonPath('run.totals.employees', 10)
            ->assertJsonPath('period.id', $this->id('pp-1'))->assertJsonPath('exceptionCount', 3)
            ->assertJsonPath('permissions', ['canPrepare' => true, 'canApprove' => false, 'canExport' => true, 'canReopen' => false, 'canDecideComponents' => true, 'isPreparer' => true]);
        $this->assertStringStartsWith('sha256:', $payroll->json('run.inputHash'));
        $codes = array_column($payroll->json('lines'), 'employeeCode');
        $sorted = $codes;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $codes);
        $ali = $this->lineOf($payroll->json(), 'ali');
        $this->assertSame(['Ali Hassan', 'MONTHLY', '106500.00', []], [$ali['employeeName'], $ali['basis'], $ali['net'], $ali['exceptions']]);
        $this->assertSame('HOURLY', $this->lineOf($payroll->json(), 'hira')['basis']);
        $this->assertSame(["Owner's own payroll line requires a recorded exception"], $this->lineOf($payroll->json(), 'ayesha')['exceptions']);
        $this->assertTrue($this->audited('payroll.run.read', $run));

        $owner = $this->as('ayesha')->getApi("/payroll-runs/$run")->assertOk();
        $owner->assertJsonPath('permissions', ['canPrepare' => false, 'canApprove' => true, 'canExport' => false, 'canReopen' => true, 'canDecideComponents' => true, 'isPreparer' => false]);
        $this->assertNotEmpty($owner->json('reauthValidUntil'));
    }

    /** AC08: base 100000 + bonus 5000 + approved overtime 2500 - authorized deduction 1000 = 106500. */
    public function test_seeded_payroll_example_returns_106500(): void
    {
        $response = $this->as('omar')->getApi('/payroll-lines/'.$this->lineId('ali'))->assertOk();
        $response->assertJsonPath('line.gross', '107500.00')->assertJsonPath('line.deductions', '1000.00')->assertJsonPath('line.net', '106500.00')
            ->assertJsonPath('line.employeeId', $this->emp('ali'))->assertJsonPath('line.exceptions', [])
            ->assertJsonPath('run.id', $this->id('run-1'))
            ->assertJsonPath('profile.basis', 'MONTHLY')->assertJsonPath('profile.proration', 'CALENDAR_DAY')->assertJsonPath('profile.currency', 'PKR')
            ->assertJsonPath('employee', ['id' => $this->emp('ali'), 'displayName' => 'Ali Hassan', 'employeeCode' => 'LP-007', 'title' => 'Graphic Designer']);
        $components = $response->json('line.components');
        $this->assertSame(['BASE', 'BONUS', 'OVERTIME', 'DEDUCTION'], array_column($components, 'category'));
        $this->assertSame(['100000.00', '5000.00', '2500.00', '1000.00'], array_column($components, 'amount'));
        $this->assertSame('FULL_RATE', $components[2]['otRateBasis']);
        foreach ($components as $component) {
            $this->assertSame('APPROVED', $component['status']);
            $this->assertNotSame($component['proposedBy'], $component['approvedBy']);
        }
        $this->assertTrue($this->audited('payroll.line.read', $this->lineId('ali')));
    }

    public function test_compensation_profiles_are_restricted_sorted_and_audited(): void
    {
        $before = AuditEvent::query()->withoutGlobalScopes()->where('action', 'compensation.read')->count();
        $rows = $this->as('omar')->getApi('/compensation')->assertOk()->json();
        $this->assertCount(12, $rows);
        $codes = array_column($rows, 'employeeCode');
        $sorted = $codes;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $codes);
        $ali = array_values(array_filter($rows, fn ($r) => $r['employeeId'] === $this->emp('ali')));
        $this->assertSame(['2026-01-01', '2025-07-01'], array_column($ali, 'effectiveFrom'));
        $this->assertSame([true, false], array_column($ali, 'current'));
        $this->assertSame('2025-12-31', $ali[1]['effectiveTo']);
        $this->assertArrayNotHasKey('effectiveTo', $ali[0]);
        $this->assertSame('Ali Hassan', $ali[0]['employeeName']);
        $this->assertEqualsWithDelta(100000.0, (float) $ali[0]['baseRate'], 0.0001);
        $this->assertArrayNotHasKey('approvedBy', $ali[0]);
        $this->assertSame($before + 1, AuditEvent::query()->withoutGlobalScopes()->where('action', 'compensation.read')->count());

        $this->as('ayesha')->getApi('/compensation')->assertOk();
    }

    public function test_employees_see_only_their_own_payslips(): void
    {
        $mine = $this->as('ali')->getApi('/me/payslips')->assertOk();
        $this->assertSame([$this->id('ps-run-2-emp-ali')], array_column($mine->json('items'), 'id'));
        $mine->assertJsonPath('items.0.employeeId', $this->emp('ali'))->assertJsonPath('items.0.net', '100000.00')->assertJsonPath('items.0.currency', 'PKR');
        $this->assertStringContainsString('no-store', (string) $mine->headers->get('Cache-Control'));

        $own = $this->getApi('/payslips/'.$this->id('ps-run-2-emp-ali'))->assertOk();
        $own->assertJsonPath('payslip.net', '100000.00')->assertJsonPath('payslip.approvalId', $this->id('appr-2'))
            ->assertJsonPath('approval.id', $this->id('appr-2'))->assertJsonPath('approval.ownerId', $this->emp('ayesha'))
            ->assertJsonPath('employee', ['displayName' => 'Ali Hassan', 'employeeCode' => 'LP-007', 'title' => 'Graphic Designer'])
            ->assertJsonPath('organization', 'Legacy Pixels')
            ->assertJsonPath('payslip.lines.0.category', 'BASE');
        $this->assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));
        $this->assertFalse($this->audited('payslip.read', $this->id('ps-run-2-emp-ali')));

        // AC01: changing the id to a colleague's payslip is indistinguishable from a missing one.
        $this->assertApiError($this->getApi('/payslips/'.$this->id('ps-run-2-emp-fatima')), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('bilal')->getApi('/payslips/'.$this->id('ps-run-2-emp-ali')), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('hamza')->getApi('/payslips/'.$this->id('ps-run-2-emp-ali')), 404, 'NOT_FOUND');
    }

    public function test_payroll_staff_reads_of_payslips_are_audited(): void
    {
        $id = $this->id('ps-run-2-emp-ali');
        $this->as('omar')->getApi("/payslips/$id")->assertOk()->assertJsonPath('payslip.employeeId', $this->emp('ali'));
        $this->assertTrue($this->audited('payslip.read', $id));
        // The payroll officer's own list contains only their own payslip.
        $this->assertSame([$this->emp('omar')], array_values(array_unique(array_column($this->getApi('/me/payslips')->json('items'), 'employeeId'))));
    }
}
