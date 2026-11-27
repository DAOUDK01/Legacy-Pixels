<?php

namespace Tests\Feature\Payroll;

use App\Models\Notification;
use App\Models\PayComponent;
use App\Models\PayrollApproval;
use App\Models\Payslip;
use Illuminate\Support\Facades\DB;

/**
 * Submit for review, owner exception and owner approval (specification sections 3, 14, 24; AC08):
 * duplicate approval locks once; a changed hash, missing rate, pending overtime, negative net and
 * approval by the preparer are blocked.
 */
class PayrollApprovalTest extends PayrollTestCase
{
    private function approve(array $body, ?int $version): \Illuminate\Testing\TestResponse
    {
        return $this->postApi('/payroll-runs/'.$this->id('run-1').'/approve', $body, $version === null ? [] : $this->ifMatch($version));
    }

    /* ------------------------------------------------------------ submit for review */

    public function test_only_the_preparer_role_submits_a_draft_for_review(): void
    {
        $this->quietPeriod('pp-1');
        $run = $this->id('run-1');
        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/$run/submit-review", [], $this->ifMatch(3)), 409, 'INVALID_TRANSITION'); // already under review
        $this->as('ayesha')->postApi('/payroll-components/'.$this->componentId('fatima', 1).'/decision', ['decision' => 'APPROVE'])->assertOk(); // -> DRAFT v4
        $this->assertApiError($this->postApi("/payroll-runs/$run/submit-review", [], $this->ifMatch(4)), 403, 'FORBIDDEN'); // the owner does not prepare
        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/$run/submit-review", [], $this->ifMatch(3)), 409, 'VERSION_CONFLICT');

        $before = Notification::query()->where('user_id', $this->usr('ayesha'))->where('kind', 'PAYROLL_PUBLISHED')->count();
        $response = $this->postApi("/payroll-runs/$run/submit-review", [], $this->ifMatch(4))->assertOk();
        $response->assertJsonPath('run.state', 'UNDER_REVIEW')->assertJsonPath('run.version', 5)->assertJsonPath('exceptionCount', 2);
        $this->assertTrue($this->audited('payroll.run.submit_review', $run));
        $this->assertSame($before + 1, Notification::query()->where('user_id', $this->usr('ayesha'))->where('kind', 'PAYROLL_PUBLISHED')->count());
    }

    public function test_submit_review_recomputes_blocking_exceptions_from_current_inputs(): void
    {
        $period = $this->quietPeriod('pp-1');
        $run = $this->id('run-1');
        DB::table('payroll_runs')->where('id', $run)->update(['state' => 'DRAFT']);
        $this->attendance('zara', $period->start_date->toDateString(), 480, 240, ['status' => 'INCOMPLETE']);
        $this->attendance('zara', $period->start_date->copy()->addDay()->toDateString(), 480, 480, ['provisional' => true]);
        $this->overtime('hamza', $period->end_date->toDateString(), ['status' => 'MANAGER_RECOMMENDED']);
        $this->profile('bilal', $period->start_date->copy()->addDays(9)->toDateString(), null, 'MONTHLY', '180000');
        DB::table('compensation_profiles')->where('id', $this->id('cp-emp-sana'))->update(['currency' => 'USD']);
        DB::table('compensation_profiles')->where('employee_id', $this->emp('hira'))->delete();

        $detail = $this->as('omar')->postApi("/payroll-runs/$run/submit-review", [], $this->ifMatch(3))->assertOk()->json();
        $this->assertSame(['Unresolved attendance (2 incomplete or provisional day(s))'], $this->lineOf($detail, 'zara')['exceptions']);
        $this->assertSame(['Overtime awaiting validation (1 request(s) in the period)'], $this->lineOf($detail, 'hamza')['exceptions']);
        $this->assertSame(['Overlapping rate periods'], $this->lineOf($detail, 'bilal')['exceptions']);
        $this->assertSame(['Unsupported currency (USD profile, PKR period)'], $this->lineOf($detail, 'sana')['exceptions']);
        $this->assertSame(['Missing compensation profile'], $this->lineOf($detail, 'hira')['exceptions']);
        $this->assertSame(8, $detail['exceptionCount']); // five above + the three seeded ones
    }

    /* ------------------------------------------------------------ owner exception */

    public function test_owner_line_needs_an_explicit_recorded_exception(): void
    {
        $this->quietPeriod('pp-1');
        $run = $this->id('run-1');
        $body = ['employeeId' => $this->emp('ayesha'), 'reason' => self::OWNER_NOTE];
        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/$run/owner-exception", $body), 403, 'FORBIDDEN');
        $this->as('ayesha');
        $this->assertApiError($this->postApi("/payroll-runs/$run/owner-exception", ['employeeId' => $this->emp('ali'), 'reason' => self::OWNER_NOTE]), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['employeeId']]);
        $this->assertApiError($this->postApi("/payroll-runs/$run/owner-exception", ['employeeId' => $this->emp('ayesha'), 'reason' => 'ok']), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['reason']]);

        $response = $this->postApi("/payroll-runs/$run/owner-exception", $body)->assertOk();
        $response->assertJsonPath('exceptionCount', 2)->assertJsonPath('run.version', 4)->assertJsonPath('run.state', 'UNDER_REVIEW')
            ->assertJsonPath('run.ownerExceptions.0.employeeId', $this->emp('ayesha'))->assertJsonPath('run.ownerExceptions.0.by', $this->emp('ayesha'))
            ->assertJsonPath('run.ownerExceptions.0.reason', self::OWNER_NOTE);
        $this->assertSame([], $this->lineOf($response->json(), 'ayesha')['exceptions']);
        $this->assertTrue($this->audited('payroll.owner_exception.record', $run));

        // Recording it again replaces the entry instead of stacking duplicates.
        $this->postApi("/payroll-runs/$run/owner-exception", $body)->assertOk();
        $this->assertCount(1, $this->payrollRun()->owner_exceptions);

        $this->assertApiError($this->postApi('/payroll-runs/'.$this->id('run-2').'/owner-exception', $body), 409, 'INVALID_TRANSITION');
    }

    /* ------------------------------------------------------------ approval guards */

    public function test_approval_is_blocked_while_exceptions_are_open(): void
    {
        $this->quietPeriod('pp-1');
        $response = $this->as('ayesha')->approve($this->approvalBody(), 3);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('3 blocking exception(s)', $response->json('message'));
        $this->assertStringContainsString('Unapproved component pending', $response->json('message'));
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);
        $this->assertSame(0, PayrollApproval::query()->where('run_id', $this->id('run-1'))->count());
        $this->assertSame(0, Payslip::query()->where('run_id', $this->id('run-1'))->count());
    }

    public function test_the_preparer_can_never_approve_their_own_batch_even_with_the_capability(): void
    {
        $run = $this->makeRun1Approvable();
        $this->assertApiError($this->as('omar')->approve($this->approvalBody($run), $run->version), 403, 'FORBIDDEN'); // no capability

        $this->grant('omar', 'payroll.approve');
        $response = $this->as('omar')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 403, 'FORBIDDEN');
        $this->assertStringContainsString('preparer', $response->json('message'));
        $this->assertTrue($this->audited('payroll.run.approve', $run->id, 'DENIED'));
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);
        $this->assertSame(0, PayrollApproval::query()->where('run_id', $run->id)->count());
    }

    public function test_stale_reauthentication_is_refused(): void
    {
        $run = $this->makeRun1Approvable();
        $this->as('ayesha')->expireReauth(11);
        $this->assertApiError($this->approve($this->approvalBody($run), $run->version), 401, 'REAUTH_REQUIRED');
        $this->reauthenticate();
        $this->assertApiError($this->approve($this->approvalBody($run, ['reauthenticationProof' => '']), $run->version), 401, 'REAUTH_REQUIRED');
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);

        $this->approve($this->approvalBody($run), $run->version)->assertOk();
    }

    public function test_approval_requires_if_match_and_an_approval_note(): void
    {
        $run = $this->makeRun1Approvable();
        $this->as('ayesha');
        $this->assertApiError($this->approve($this->approvalBody($run), null), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->approve($this->approvalBody($run), $run->version - 1), 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', $run->version);
        $this->assertApiError($this->approve($this->approvalBody($run, ['reason' => ' ']), $run->version), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['reason']]);
        $this->assertApiError($this->approve($this->approvalBody($run) + ['force' => true], $run->version), 400, 'VALIDATION_ERROR');
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);
    }

    public function test_a_changed_hash_is_a_conflict_with_the_latest_run(): void
    {
        $run = $this->makeRun1Approvable();
        $this->as('ayesha');
        $response = $this->approve($this->approvalBody($run, ['inputHash' => 'sha256:'.str_repeat('0', 64)]), $run->version);
        $this->assertApiError($response, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.inputHash', $run->input_hash)->assertJsonPath('latest.id', $run->id);

        // A line edited behind the review's back: the stored hash no longer describes the inputs.
        DB::table('pay_components')->where('id', $this->componentId('ali', 1))->update(['amount' => '9000']);
        $response = $this->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 409, 'VERSION_CONFLICT');
        $after = $this->payrollRun();
        $this->assertNotSame($run->input_hash, $after->input_hash);
        $this->assertSame($after->input_hash, $response->json('latest.inputHash'));
        $this->assertSame('DRAFT', $after->state); // the pending approval is void
        $this->assertSame(0, PayrollApproval::query()->where('run_id', $run->id)->count());
    }

    public function test_a_line_changed_under_review_returns_the_run_to_draft(): void
    {
        $run = $this->makeRun1Approvable();
        $this->as('omar')->postApi('/payroll-lines/'.$this->lineId('zara').'/components', ['category' => 'BONUS', 'amount' => '100', 'description' => 'Late bonus', 'evidence' => 'memo'], $this->ifMatch($run->version))->assertOk();
        $this->assertApiError($this->as('ayesha')->approve($this->approvalBody($run), $run->version), 409, 'VERSION_CONFLICT');
        $this->assertApiError($this->approve($this->approvalBody(), $this->payrollRun()->version), 409, 'INVALID_TRANSITION');
    }

    public function test_missing_wage_profile_blocks_approval(): void
    {
        $run = $this->makeRun1Approvable();
        DB::table('compensation_profiles')->where('employee_id', $this->emp('ali'))->delete();
        $response = $this->as('ayesha')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Ali Hassan: Missing compensation profile', $response->json('message'));
        // The refreshed exception queue is kept so the owner can see why approval was refused.
        $this->assertSame(['Missing compensation profile'], $this->line('ali')->exceptions);
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);
    }

    public function test_pending_overtime_blocks_approval(): void
    {
        $run = $this->makeRun1Approvable();
        // An overtime request in the period that payroll has not validated yet.
        $this->overtime('hamza', $this->period('pp-1')->end_date->toDateString(), ['status' => 'PENDING', 'approved_minutes' => null]);
        $response = $this->as('ayesha')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Overtime awaiting validation', $response->json('message'));

        // A proposed (unapproved) overtime component on a line.
        $this->quietPeriod('pp-1');
        $this->as('omar')->postApi('/payroll-lines/'.$this->lineId('hamza').'/components', ['category' => 'OVERTIME', 'amount' => '3000', 'description' => 'Launch weekend', 'evidence' => 'OT-12', 'otRateBasis' => 'FULL_RATE'])->assertOk();
        $this->postApi("/payroll-runs/{$run->id}/submit-review", [], $this->ifMatch($this->payrollRun()->version))->assertOk()->assertJsonPath('exceptionCount', 1);
        $run = $this->payrollRun();
        $response = $this->as('ayesha')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Hamza Qureshi: Unapproved component pending', $response->json('message'));
        $this->assertSame(0, PayrollApproval::query()->where('run_id', $run->id)->count());
    }

    public function test_negative_net_blocks_approval(): void
    {
        $run = $this->makeRun1Approvable();
        $this->as('omar')->postApi('/payroll-lines/'.$this->lineId('usman').'/components', ['category' => 'DEDUCTION', 'amount' => '500000', 'description' => 'Recovery', 'evidence' => 'Signed authorization EQ-9'])->assertOk();
        $deduction = PayComponent::query()->where('line_id', $this->lineId('usman'))->where('category', 'DEDUCTION')->value('id');
        $this->as('ayesha')->postApi("/payroll-components/$deduction/decision", ['decision' => 'APPROVE'])->assertOk();
        $this->as('omar')->postApi("/payroll-runs/{$run->id}/submit-review", [], $this->ifMatch($this->payrollRun()->version))->assertOk();
        $run = $this->payrollRun();
        $response = $this->as('ayesha')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Usman Tariq: Negative net payable', $response->json('message'));
        $this->assertSame('UNDER_REVIEW', $this->payrollRun()->state);
    }

    public function test_unresolved_attendance_blocks_approval(): void
    {
        $run = $this->makeRun1Approvable();
        $this->attendance('fatima', $this->period('pp-1')->start_date->toDateString(), 480, 200, ['status' => 'INCOMPLETE', 'provisional' => true]);
        $response = $this->as('ayesha')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Fatima Noor: Unresolved attendance', $response->json('message'));
    }

    /* ------------------------------------------------------------ the successful path */

    public function test_owner_approval_locks_once_publishes_payslips_and_is_idempotent(): void
    {
        $this->quietPeriod('pp-1');
        $runId = $this->id('run-1');

        // The owner approves the two proposed components; each change returns the run to Draft.
        $this->as('ayesha')->postApi('/payroll-components/'.$this->componentId('fatima', 1).'/decision', ['decision' => 'APPROVE'])->assertOk();
        $this->postApi('/payroll-components/'.$this->componentId('usman', 1).'/decision', ['decision' => 'APPROVE'])->assertOk();
        $this->assertSame(['DRAFT', 5], [$this->payrollRun()->state, $this->payrollRun()->version]);
        // Payroll re-submits, the owner records the exception for their own line.
        $this->as('omar')->postApi("/payroll-runs/$runId/submit-review", [], $this->ifMatch(5))->assertOk()->assertJsonPath('exceptionCount', 1);
        $detail = $this->as('ayesha')->postApi("/payroll-runs/$runId/owner-exception", ['employeeId' => $this->emp('ayesha'), 'reason' => self::OWNER_NOTE])->assertOk();
        $detail->assertJsonPath('exceptionCount', 0)->assertJsonPath('run.version', 7)->assertJsonPath('permissions.canApprove', true);
        $hash = $detail->json('run.inputHash');
        $net = $detail->json('run.totals.net');
        $this->assertSame('1550300.00', $net); // 1,541,000 base + 6,500 (Ali) + 1,600 (Fatima) + 1,200 (Usman)

        // Re-authentication older than 10 minutes is refused; a fresh one is accepted.
        $body = ['inputHash' => $hash, 'reauthenticationProof' => 'session', 'reason' => 'Reviewed register, exceptions and owner line exception.'];
        $this->expireReauth(15);
        $this->assertApiError($this->postApi("/payroll-runs/$runId/approve", $body, $this->ifMatch(7)), 401, 'REAUTH_REQUIRED');
        $this->reauthenticate();
        $ownerNotices = Notification::query()->where('user_id', $this->usr('ali'))->where('kind', 'PAYROLL_PUBLISHED')->count();

        $approved = $this->postApi("/payroll-runs/$runId/approve", $body, $this->ifMatch(7))->assertOk();
        $approved->assertJsonPath('run.state', 'LOCKED')->assertJsonPath('run.version', 8)->assertJsonPath('run.inputHash', $hash)
            ->assertJsonPath('approval.ownerId', $this->emp('ayesha'))->assertJsonPath('approval.inputHash', $hash)
            ->assertJsonPath('run.approvals.0.id', $approved->json('approval.id'));
        $approvalId = $approved->json('approval.id');
        $this->assertNotEmpty($approved->json('run.lockedAt'));

        // Inputs and payslip snapshots are locked atomically; the period is closed.
        $approval = PayrollApproval::query()->where('run_id', $runId)->sole();
        $this->assertSame([$approvalId, $hash, $net, 'PKR'], [$approval->id, $approval->input_hash, $approval->totals['net'], $approval->totals['currency']]);
        $this->assertNotNull($approval->auth_time);
        $this->assertSame('CLOSED', $this->period('pp-1')->state);
        $this->assertSame(10, Payslip::query()->where('run_id', $runId)->where('approval_id', $approvalId)->count());
        $this->assertTrue($this->audited('payroll.run.approve', $runId));

        // Employees are told, and each sees only their own payslip with every line and the approval reference.
        $this->assertSame($ownerNotices + 1, Notification::query()->where('user_id', $this->usr('ali'))->where('kind', 'PAYROLL_PUBLISHED')->count());
        $mine = $this->as('ali')->getApi('/me/payslips')->assertOk()->json('items');
        $this->assertCount(2, $mine);
        $this->assertSame([$runId, '106500.00', $approvalId], [$mine[0]['runId'], $mine[0]['net'], $mine[0]['approvalId']]);
        $payslip = $this->getApi('/payslips/'.$mine[0]['id'])->assertOk();
        $payslip->assertJsonPath('approval.id', $approvalId)->assertJsonPath('payslip.gross', '107500.00')->assertJsonPath('payslip.deductions', '1000.00');
        $this->assertSame(['100000.00', '5000.00', '2500.00', '1000.00'], array_column($payslip->json('payslip.lines'), 'amount'));
        $this->assertApiError($this->as('fatima')->getApi('/payslips/'.$mine[0]['id']), 404, 'NOT_FOUND');

        // A duplicate approval request returns the same result and never locks twice.
        $again = $this->as('ayesha')->postApi("/payroll-runs/$runId/approve", $body, $this->ifMatch(7))->assertOk();
        $again->assertJsonPath('approval.id', $approvalId)->assertJsonPath('run.state', 'LOCKED')->assertJsonPath('run.version', 8)
            ->assertJsonPath('run.lockedAt', $approved->json('run.lockedAt'));
        $this->assertSame(1, PayrollApproval::query()->where('run_id', $runId)->count());
        $this->assertSame(10, Payslip::query()->where('run_id', $runId)->count());

        // A different batch hash against the locked run is not an approval.
        $this->assertApiError($this->postApi("/payroll-runs/$runId/approve", ['inputHash' => 'sha256:other'] + $body, $this->ifMatch(8)), 409, 'INVALID_TRANSITION');
        // Locked inputs no longer change.
        $this->assertApiError($this->as('omar')->postApi('/payroll-lines/'.$this->lineId('ali').'/components', ['category' => 'BONUS', 'amount' => '1', 'description' => 'x', 'evidence' => 'y']), 409, 'INVALID_TRANSITION');
    }

    public function test_an_approver_with_their_own_line_in_the_batch_needs_a_recorded_exception(): void
    {
        $run = $this->makeRun1Approvable();
        // Sana is not an owner but holds an explicit approval grant; her own pay is in this batch.
        $this->grant('sana', 'payroll.approve');
        $this->grant('sana', 'payroll.read');
        $response = $this->as('sana')->approve($this->approvalBody($run), $run->version);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('own payroll line', $response->json('message'));
        $this->assertSame(0, PayrollApproval::query()->where('run_id', $run->id)->count());
    }
}
