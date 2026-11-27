<?php

namespace Tests\Feature\Payroll;

use App\Models\PayComponent;
use Database\Seeders\Demo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Bonus, overtime, deduction and adjustment lines: evidence, proposer, approver, separation of duties. */
class PayrollComponentsTest extends PayrollTestCase
{
    private function propose(string $persona, array $body, ?int $version = null): \Illuminate\Testing\TestResponse
    {
        return $this->postApi('/payroll-lines/'.$this->lineId($persona).'/components', $body, $version === null ? [] : $this->ifMatch($version));
    }

    public function test_proposing_a_component_invalidates_the_pending_owner_approval(): void
    {
        $this->quietPeriod('pp-1');
        $before = $this->payrollRun();
        $response = $this->as('omar')->propose('ali', ['category' => 'BONUS', 'amount' => '2500.5', 'description' => ' Quarter-end bonus ', 'evidence' => 'Owner memo BON-15'], 3)->assertOk();

        $response->assertJsonPath('id', $this->lineId('ali'))->assertJsonPath('net', '106500.00')->assertJsonPath('exceptions', ['Unapproved component pending']);
        $added = collect($response->json('components'))->last();
        $this->assertSame(['BONUS', 'Quarter-end bonus', '2500.50', 'PROPOSED', $this->emp('omar'), 'Owner memo BON-15'], [
            $added['category'], $added['description'], $added['amount'], $added['status'], $added['proposedBy'], $added['evidence'],
        ]);
        $this->assertArrayNotHasKey('approvedBy', $added);

        $after = $this->payrollRun();
        $this->assertSame('DRAFT', $after->state);
        $this->assertSame(4, $after->version);
        $this->assertNotSame($before->input_hash, $after->input_hash);
        $this->assertSame($before->totals['net'], $after->totals['net']); // proposed lines do not count
        $this->assertTrue($this->audited('payroll.component.propose', $this->lineId('ali')));
        $this->assertTrue($this->audited('payroll.run.approval_invalidated', $after->id));
    }

    public function test_stale_version_is_a_conflict_with_the_latest_run(): void
    {
        $response = $this->as('omar')->propose('ali', ['category' => 'BONUS', 'amount' => '10', 'description' => 'x', 'evidence' => 'memo'], 2);
        $this->assertApiError($response, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.id', $this->id('run-1'))->assertJsonPath('latest.version', 3);
        $this->assertSame(4, PayComponent::query()->where('line_id', $this->lineId('ali'))->count());
    }

    public function test_every_component_needs_category_amount_explanation_and_evidence(): void
    {
        $this->as('omar');
        $this->assertApiError($this->propose('ali', ['category' => 'FINE', 'amount' => '-5', 'description' => '  ']), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['category', 'amount', 'description']]);
        foreach (['0', '0.00', 'abc', '1.23456', '12,50', '1e3'] as $amount) {
            $this->assertApiError($this->propose('ali', ['category' => 'BONUS', 'amount' => $amount, 'description' => 'x', 'evidence' => 'memo']), 400, 'VALIDATION_ERROR')
                ->assertJsonPath('fieldErrors.amount', 'Enter a positive amount with up to 4 decimals.');
        }
        $this->assertApiError($this->propose('ali', ['category' => 'BONUS', 'amount' => '100', 'description' => 'Bonus']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.evidence', 'Reference the evidence or approval for this line.');
        $this->assertApiError($this->propose('ali', ['category' => 'OVERTIME', 'amount' => '100', 'description' => 'OT', 'evidence' => 'OT-9']), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['otRateBasis']]);
        $this->assertApiError($this->propose('ali', ['category' => 'BONUS', 'amount' => '100', 'description' => 'x', 'evidence' => 'y', 'status' => 'APPROVED']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.status', 'Unknown property.');
        $this->assertSame(3, $this->payrollRun()->version);
    }

    public function test_deduction_without_documented_authorization_is_refused(): void
    {
        $this->as('omar');
        foreach ([null, '', '  ', 'late'] as $evidence) {
            $body = ['category' => 'DEDUCTION', 'amount' => '500', 'description' => 'Lateness fine'] + ($evidence === null ? [] : ['evidence' => $evidence]);
            $this->assertApiError($this->propose('ali', $body), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['evidence']]);
        }
        $this->assertSame(0, PayComponent::query()->where('line_id', $this->lineId('ali'))->where('description', 'Lateness fine')->count());

        // With a documented basis it is only a proposal; it never reduces pay until someone else approves it.
        $ok = $this->propose('ali', ['category' => 'DEDUCTION', 'amount' => '500', 'description' => 'Advance recovery', 'evidence' => 'Signed authorization ADV-23'])->assertOk();
        $ok->assertJsonPath('deductions', '1000.00')->assertJsonPath('net', '106500.00');
    }

    public function test_deductions_require_an_approved_compensation_policy(): void
    {
        DB::table('policy_versions')->where('type', 'COMPENSATION')->update(['status' => 'DRAFT']);
        $response = $this->as('omar')->propose('ali', ['category' => 'DEDUCTION', 'amount' => '500', 'description' => 'Advance recovery', 'evidence' => 'Signed authorization ADV-23']);
        $this->assertApiError($response, 422, 'POLICY_BLOCKED');
    }

    public function test_overtime_records_the_rate_basis_and_adjustments_link_to_the_original(): void
    {
        $this->as('omar');
        $ot = $this->propose('fatima', ['category' => 'OVERTIME', 'amount' => '750', 'description' => 'Weekend premium', 'evidence' => 'OT-7', 'otRateBasis' => 'PREMIUM_ONLY'])->assertOk();
        $this->assertSame('PREMIUM_ONLY', collect($ot->json('components'))->last()['otRateBasis']);

        $original = $this->componentId('usman', 0, 'run-2');
        $adjustment = $this->propose('usman', ['category' => 'ADJUSTMENT', 'amount' => '300', 'description' => 'Correction of September base', 'evidence' => 'COR-2', 'correctionOf' => $original])->assertOk();
        $this->assertSame($original, collect($adjustment->json('components'))->last()['correctionOf']);

        $bad = $this->propose('usman', ['category' => 'ADJUSTMENT', 'amount' => '300', 'description' => 'x', 'evidence' => 'COR-3', 'correctionOf' => (string) Str::uuid7()]);
        $this->assertApiError($bad, 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['correctionOf']]);
    }

    public function test_owner_approves_a_proposed_component_and_totals_follow(): void
    {
        $this->quietPeriod('pp-1');
        $id = $this->componentId('fatima', 1);
        $response = $this->as('ayesha')->postApi("/payroll-components/$id/decision", ['decision' => 'APPROVE'])->assertOk();
        $response->assertJsonPath('id', $this->lineId('fatima'))->assertJsonPath('gross', '111600.00')->assertJsonPath('net', '111600.00')->assertJsonPath('exceptions', []);
        $component = collect($response->json('components'))->firstWhere('id', $id);
        $this->assertSame(['APPROVED', $this->emp('ayesha'), $this->emp('omar')], [$component['status'], $component['approvedBy'], $component['proposedBy']]);
        $run = $this->payrollRun();
        $this->assertSame(['DRAFT', 4], [$run->state, $run->version]); // a changed line invalidates the pending approval
        $this->assertTrue($this->audited('payroll.component.approve', $id));

        $this->assertApiError($this->postApi("/payroll-components/$id/decision", ['decision' => 'REJECT', 'reason' => 'Changed my mind']), 409, 'INVALID_TRANSITION');
    }

    public function test_rejecting_needs_a_reason_and_rejected_lines_never_count(): void
    {
        $id = $this->componentId('usman', 1);
        $this->as('ayesha');
        $this->assertApiError($this->postApi("/payroll-components/$id/decision", ['decision' => 'MAYBE']), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['decision']]);
        $this->assertApiError($this->postApi("/payroll-components/$id/decision", ['decision' => 'REJECT', 'reason' => ' ']), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['reason']]);
        $response = $this->postApi("/payroll-components/$id/decision", ['decision' => 'REJECT', 'reason' => 'Not supported by the attendance record'])->assertOk();
        $response->assertJsonPath('net', '95000.00');
        $this->assertSame('REJECTED', collect($response->json('components'))->firstWhere('id', $id)['status']);
        $this->assertNotContains('Unapproved component pending', $response->json('exceptions'));
        $this->assertSame('Not supported by the attendance record', PayComponent::query()->find($id)->decision_reason);
        $this->assertTrue($this->audited('payroll.component.reject', $id));
    }

    public function test_nobody_approves_a_component_they_proposed(): void
    {
        // Even with the owner capability, the proposer needs a second person.
        $this->grant('omar', 'payroll.approve');
        $id = $this->componentId('usman', 1);
        $this->assertApiError($this->as('omar')->postApi("/payroll-components/$id/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        // Overtime validation rights do not help either: Omar proposed Fatima's overtime line himself.
        $this->assertApiError($this->postApi('/payroll-components/'.$this->componentId('fatima', 1).'/decision', ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertSame('PROPOSED', PayComponent::query()->find($id)->status);
        $this->assertTrue($this->audited('payroll.component.decide', $id, 'DENIED'));
        $this->assertSame(3, $this->payrollRun()->version);
    }

    public function test_nobody_approves_components_of_their_own_pay(): void
    {
        $this->as('omar')->propose('ayesha', ['category' => 'BONUS', 'amount' => '50000', 'description' => 'Founder bonus', 'evidence' => 'Board note'])->assertOk();
        $id = PayComponent::query()->where('line_id', $this->lineId('ayesha'))->where('status', 'PROPOSED')->value('id');
        $this->assertApiError($this->as('ayesha')->postApi("/payroll-components/$id/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertSame('PROPOSED', PayComponent::query()->find($id)->status);
    }

    public function test_overtime_validators_decide_overtime_lines_only(): void
    {
        $this->quietPeriod('pp-1');
        $make = function (string $category): string {
            $id = (string) Str::uuid7();
            DB::table('pay_components')->insert([
                'id' => $id, 'organization_id' => Demo::org(), 'line_id' => $this->lineId('zara'), 'category' => $category, 'description' => "Test $category",
                'amount' => '900', 'status' => 'PROPOSED', 'proposed_by' => $this->emp('sana'), 'evidence' => 'REF-1',
                'ot_rate_basis' => $category === 'OVERTIME' ? 'FULL_RATE' : null, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        };
        $bonus = $make('BONUS');
        $overtime = $make('OVERTIME');
        $this->as('omar');
        $this->assertApiError($this->postApi("/payroll-components/$bonus/decision", ['decision' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->postApi("/payroll-components/$overtime/decision", ['decision' => 'APPROVE'])->assertOk()->assertJsonPath('gross', '150900.00');
        $this->assertSame($this->emp('omar'), PayComponent::query()->find($overtime)->approved_by);
    }

    public function test_negative_net_payable_is_a_blocking_exception_not_a_carried_debt(): void
    {
        $this->quietPeriod('pp-1');
        $this->as('omar')->propose('usman', ['category' => 'DEDUCTION', 'amount' => '120000', 'description' => 'Equipment recovery', 'evidence' => 'Signed authorization EQ-4'])->assertOk();
        $id = PayComponent::query()->where('line_id', $this->lineId('usman'))->where('category', 'DEDUCTION')->value('id');
        $response = $this->as('ayesha')->postApi("/payroll-components/$id/decision", ['decision' => 'APPROVE'])->assertOk();
        $response->assertJsonPath('gross', '95000.00')->assertJsonPath('deductions', '120000.00')->assertJsonPath('net', '-25000.00');
        $this->assertContains('Negative net payable', $response->json('exceptions'));
    }

    public function test_locked_and_paid_runs_cannot_be_changed(): void
    {
        $paidLine = $this->lineId('ali', 'run-2');
        $response = $this->as('omar')->postApi("/payroll-lines/$paidLine/components", ['category' => 'BONUS', 'amount' => '10', 'description' => 'Late bonus', 'evidence' => 'memo'], $this->ifMatch(6));
        $this->assertApiError($response, 409, 'INVALID_TRANSITION');
        $this->assertStringContainsString('next period', $response->json('message'));
        $this->assertStringContainsString('correctionOf', $response->json('message'));
        $this->assertSame(1, PayComponent::query()->where('line_id', $paidLine)->count());
        $this->assertSame(6, $this->payrollRun('run-2')->version);
    }
}
