<?php

namespace Tests\Feature\Payroll;

use App\Domain\Payroll\RegisterCsv;
use App\Models\Notification;
use App\Models\PayComponent;
use App\Models\PayrollApproval;
use App\Models\PayrollExport;
use App\Models\PayrollLine;
use App\Models\Payslip;
use Illuminate\Support\Facades\DB;

/**
 * Locked -> Exported -> Marked paid, and owner-controlled reopening (specification sections 14, 16):
 * exports are identified, audited and injection-safe; paid snapshots never change.
 */
class PayrollLifecycleTest extends PayrollTestCase
{
    /* ------------------------------------------------------------ export */

    public function test_only_locked_runs_are_exported_and_only_with_the_export_capability(): void
    {
        $run = $this->id('run-1');
        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/$run/exports"), 409, 'INVALID_TRANSITION'); // still under review
        $this->lockRun1();
        $this->assertApiError($this->as('ayesha')->postApi("/payroll-runs/$run/exports"), 403, 'FORBIDDEN'); // the owner approves, payroll exports
        $this->assertApiError($this->as('ali')->postApi("/payroll-runs/$run/exports"), 403, 'FORBIDDEN');
        $this->assertSame(0, PayrollExport::query()->where('run_id', $run)->count());
    }

    public function test_export_is_identified_with_the_exporter_recorded_expiring_and_audited(): void
    {
        config(['portal.exports.ttl_hours' => 6]);
        $approval = $this->lockRun1()['approval'];
        $run = $this->payrollRun();
        $this->travelTo(now()->startOfSecond());

        $response = $this->as('omar')->postApi("/payroll-runs/{$run->id}/exports")->assertOk();
        $response->assertJsonPath('filename', 'payroll-'.substr($this->period('pp-1')->start_date->toDateString(), 0, 7).'-rev1.csv')
            ->assertJsonPath('export.by', $this->emp('omar'))->assertJsonPath('export.format', 'CSV');
        $export = PayrollExport::query()->where('run_id', $run->id)->sole();
        $this->assertSame($export->id, $response->json('export.id'));
        $this->assertSame($this->emp('omar'), $export->exported_by);
        $this->assertTrue($export->exported_at->copy()->addHours(6)->equalTo($export->expires_at)); // config('portal.exports.ttl_hours')
        $this->assertFalse($export->isExpired());

        $rows = array_map('str_getcsv', explode("\r\n", $response->json('csv')));
        $this->assertStringStartsWith('# CONFIDENTIAL payroll register', $rows[0][0]);
        $this->assertStringContainsString('exported by Omar Farooq', $rows[0][0]);
        $this->assertStringContainsString($export->id, $rows[0][0]);
        $this->assertSame($rows[0][0], $export->watermark);
        $this->assertSame(['employee_code', 'employee', 'gross', 'deductions', 'net', 'currency', 'approval_id', 'input_hash'], $rows[1]);
        $this->assertCount(2 + 10 + 1, $rows);
        $ali = collect($rows)->firstWhere(0, 'LP-007');
        $this->assertSame(['LP-007', 'Ali Hassan', '107500.00', '1000.00', '106500.00', 'PKR', $approval['id'], $run->input_hash], $ali);
        $this->assertSame(['TOTAL', '', $run->totals['gross'], $run->totals['deductions'], $run->totals['net'], 'PKR', '', ''], end($rows));

        $after = $this->payrollRun();
        $this->assertSame(['EXPORTED', $run->version + 1], [$after->state, $after->version]);
        $this->assertNotNull($after->exported_at);
        $this->assertTrue($this->audited('payroll.export', $run->id));
        $this->getApi("/payroll-runs/{$run->id}")->assertOk()->assertJsonPath('run.exports.0.id', $export->id)->assertJsonPath('run.state', 'EXPORTED');

        // Every download is its own logged export; the first export time is kept.
        $this->postApi("/payroll-runs/{$run->id}/exports")->assertOk();
        $this->assertSame(2, PayrollExport::query()->where('run_id', $run->id)->count());
        $this->assertTrue($after->exported_at->equalTo($this->payrollRun()->exported_at));
    }

    public function test_export_csv_is_safe_against_formula_injection(): void
    {
        $this->lockRun1();
        $names = [
            'ali' => '=HYPERLINK("http://evil.test","Ali")',
            'fatima' => '+SUM(1,1)',
            'usman' => '@cmd',
            'hira' => '-2+3',
            'zara' => 'Zara "Z" Khan, Jr',
            'hamza' => "\tTabbed",
        ];
        foreach ($names as $persona => $name) {
            DB::table('employees')->where('id', $this->emp($persona))->update(['display_name' => $name]);
        }
        $csv = $this->as('omar')->postApi('/payroll-runs/'.$this->id('run-1').'/exports')->assertOk()->json('csv');

        $this->assertStringContainsString('"\'=HYPERLINK(""http://evil.test"",""Ali"")"', $csv);
        $this->assertStringContainsString('"\'+SUM(1,1)"', $csv);
        $this->assertStringContainsString(",'@cmd,", $csv);
        $this->assertStringContainsString(",'-2+3,", $csv);
        $this->assertStringContainsString('"Zara ""Z"" Khan, Jr"', $csv);
        foreach (explode("\r\n", $csv) as $line) {
            foreach (str_getcsv($line) as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', (string) $cell);
            }
        }

        $this->assertSame("'\tx", RegisterCsv::cell("\tx"));
        $this->assertSame("\"'\rx\"", RegisterCsv::cell("\rx"));
        $this->assertSame('"a'."\n".'b"', RegisterCsv::cell("a\nb"));
        $this->assertSame(['plain', '', '1200.50'], [RegisterCsv::cell('plain'), RegisterCsv::cell(null), RegisterCsv::cell('1200.50')]);
    }

    /* ------------------------------------------------------------ mark paid */

    public function test_mark_paid_records_the_external_reference_and_date_only(): void
    {
        $this->lockRun1();
        $run = $this->payrollRun();
        $body = ['paymentReference' => 'BANK-BATCH-1126', 'paidDate' => '2026-11-05'];
        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/{$run->id}/mark-paid", $body, $this->ifMatch($run->version)), 409, 'INVALID_TRANSITION'); // not exported yet
        $this->postApi("/payroll-runs/{$run->id}/exports")->assertOk();
        $version = $this->payrollRun()->version;

        $this->assertApiError($this->as('bilal')->postApi("/payroll-runs/{$run->id}/mark-paid", $body, $this->ifMatch($version)), 403, 'FORBIDDEN');
        $this->as('omar');
        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/mark-paid", $body, $this->ifMatch($version - 1)), 409, 'VERSION_CONFLICT');
        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/mark-paid", ['paymentReference' => 'x', 'paidDate' => '05/11/2026'], $this->ifMatch($version)), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['paymentReference', 'paidDate']]);
        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/mark-paid", ['paymentReference' => 'BANK-1', 'paidDate' => '2026-02-31'], $this->ifMatch($version)), 400, 'VALIDATION_ERROR');

        $outbox = DB::table('outbox_events')->where('type', '!=', 'notify')->count();
        $response = $this->postApi("/payroll-runs/{$run->id}/mark-paid", $body, $this->ifMatch($version))->assertOk();
        $response->assertJsonPath('run.state', 'PAID')->assertJsonPath('run.paymentReference', 'BANK-BATCH-1126')
            ->assertJsonPath('run.paidAt', '2026-11-05T12:00:00.000Z')->assertJsonPath('run.version', $version + 1);
        $this->assertTrue($this->audited('payroll.mark_paid', $run->id));
        $this->assertSame($outbox, DB::table('outbox_events')->where('type', '!=', 'notify')->count()); // nothing initiates a payment

        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/mark-paid", $body, $this->ifMatch($version + 1)), 409, 'INVALID_TRANSITION');
        // The owner may also record the payment (payroll.approve).
        $this->assertApiError($this->as('ayesha')->postApi('/payroll-runs/'.$this->id('run-2').'/mark-paid', $body, $this->ifMatch(6)), 409, 'INVALID_TRANSITION');
    }

    /* ------------------------------------------------------------ reopen */

    public function test_reopening_a_locked_run_needs_an_owner_reason_and_creates_revision_two(): void
    {
        $approval = $this->lockRun1()['approval'];
        $run = $this->payrollRun();
        $reason = 'Attendance correction approved after lock for Usman.';
        $issued = $this->as('ali')->getApi('/me/payslips')->json('items.0.id');

        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/{$run->id}/reopen", ['reason' => $reason], $this->ifMatch($run->version)), 403, 'FORBIDDEN');
        $this->as('ayesha');
        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/reopen", ['reason' => 'oops'], $this->ifMatch($run->version)), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['reason']]);
        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/reopen", ['reason' => $reason], $this->ifMatch($run->version - 1)), 409, 'VERSION_CONFLICT');

        $response = $this->postApi("/payroll-runs/{$run->id}/reopen", ['reason' => $reason], $this->ifMatch($run->version))->assertOk();
        $response->assertJsonPath('revision', 2)->assertJsonPath('state', 'DRAFT')->assertJsonPath('version', 1)->assertJsonPath('periodId', $run->period_id)
            ->assertJsonPath('reopenedFrom', $run->id)->assertJsonPath('reopenReason', $reason)->assertJsonPath('preparedBy', $this->emp('omar'))
            ->assertJsonPath('approvals', [])->assertJsonPath('exports', [])->assertJsonPath('ownerExceptions', [])
            ->assertJsonPath('totals', $run->totals);
        $nextId = $response->json('id');
        $this->assertNotSame($run->id, $nextId);

        // The approved revision is preserved and superseded; its approval is untouched.
        $old = $this->payrollRun();
        $this->assertSame(['LOCKED', $run->version + 1, $run->input_hash], [$old->state, $old->version, $old->input_hash]);
        $this->assertNotNull($old->superseded_at);
        $this->getApi("/payroll-runs/{$run->id}")->assertOk()->assertJsonPath('run.supersededBy', $nextId)->assertJsonPath('run.approvals.0.id', $approval['id']);
        $this->assertSame(1, PayrollApproval::query()->where('run_id', $run->id)->count());
        $this->assertSame(10, PayrollLine::query()->where('run_id', $run->id)->count());
        $this->assertTrue($this->audited('payroll.run.reopen', $run->id));
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('omar'))->where('title', 'Payroll reopened')->exists());

        // The new revision carries the same lines and components; the owner's own line needs a new exception.
        $detail = $this->getApi("/payroll-runs/$nextId")->assertOk();
        $detail->assertJsonPath('exceptionCount', 1)->assertJsonPath('period.state', 'OPEN')->assertJsonPath('run.revision', 2);
        $this->assertCount(10, $detail->json('lines'));
        $ali = $this->lineOf($detail->json(), 'ali');
        $this->assertSame(['106500.00', 4], [$ali['net'], count($ali['components'])]);
        $this->assertNotSame($this->lineId('ali'), $ali['id']);
        $this->assertSame(4, PayComponent::query()->where('line_id', $this->lineId('ali'))->count()); // originals stay

        // Unpaid payslips of the superseded revision are withdrawn.
        $this->assertSame(10, Payslip::query()->where('run_id', $run->id)->whereNotNull('withdrawn_at')->count());
        $this->assertSame([$this->id('ps-run-2-emp-ali')], array_column($this->as('ali')->getApi('/me/payslips')->json('items'), 'id'));
        $this->assertApiError($this->getApi("/payslips/$issued"), 404, 'NOT_FOUND');

        // A superseded revision cannot be reopened again, exported or marked paid; the period has one active run.
        $this->as('ayesha');
        $this->assertApiError($this->postApi("/payroll-runs/{$run->id}/reopen", ['reason' => $reason], $this->ifMatch($old->version)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->as('omar')->postApi("/payroll-runs/{$run->id}/exports"), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/payroll-runs', ['periodId' => $run->period_id]), 409, 'INVALID_TRANSITION');

        // Only a new owner approval releases the revised run.
        $this->postApi("/payroll-runs/$nextId/submit-review", [], $this->ifMatch(1))->assertOk();
        $this->as('ayesha')->postApi("/payroll-runs/$nextId/owner-exception", ['employeeId' => $this->emp('ayesha'), 'reason' => self::OWNER_NOTE])->assertOk()->assertJsonPath('exceptionCount', 0);
        $next = \App\Models\PayrollRun::query()->findOrFail($nextId);
        $second = $this->postApi("/payroll-runs/$nextId/approve", $this->approvalBody($next), $this->ifMatch($next->version))->assertOk();
        $second->assertJsonPath('run.state', 'LOCKED')->assertJsonPath('run.revision', 2);
        $this->assertNotSame($approval['id'], $second->json('approval.id'));
        $this->assertCount(2, $this->as('ali')->getApi('/me/payslips')->json('items'));
    }

    public function test_only_locked_or_exported_runs_can_be_reopened(): void
    {
        $response = $this->as('ayesha')->postApi('/payroll-runs/'.$this->id('run-1').'/reopen', ['reason' => 'Reopen a run that is still under review'], $this->ifMatch(3));
        $this->assertApiError($response, 409, 'INVALID_TRANSITION');
        $this->assertSame(1, \App\Models\PayrollRun::query()->where('period_id', $this->id('pp-1'))->count());
    }

    public function test_a_paid_run_is_never_reopened_or_mutated(): void
    {
        $run = $this->id('run-2');
        $before = DB::table('payroll_runs')->where('id', $run)->first();
        $payslip = DB::table('payslips')->where('id', $this->id('ps-run-2-emp-ali'))->first();

        $response = $this->as('ayesha')->postApi("/payroll-runs/$run/reopen", ['reason' => 'Correction needed after payment was sent'], $this->ifMatch(6));
        $this->assertApiError($response, 409, 'INVALID_TRANSITION');
        $this->assertStringContainsString('next period', $response->json('message'));
        $this->assertStringContainsString('correctionOf', $response->json('message'));
        $this->assertApiError($this->postApi("/payroll-runs/$run/approve", $this->approvalBody($this->payrollRun('run-2'), ['inputHash' => 'sha256:new']), $this->ifMatch(6)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/payroll-runs/$run/owner-exception", ['employeeId' => $this->emp('ayesha'), 'reason' => self::OWNER_NOTE]), 409, 'INVALID_TRANSITION');
        $this->as('omar');
        $this->assertApiError($this->postApi("/payroll-runs/$run/submit-review", [], $this->ifMatch(6)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/payroll-runs/$run/mark-paid", ['paymentReference' => 'BANK-2', 'paidDate' => '2026-11-06'], $this->ifMatch(6)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/payroll-lines/'.$this->lineId('ali', 'run-2').'/components', ['category' => 'DEDUCTION', 'amount' => '1', 'description' => 'x', 'evidence' => 'Signed ADV-1']), 409, 'INVALID_TRANSITION');

        // Exporting a paid register again is an audited access; the paid snapshot itself is untouched.
        $this->postApi("/payroll-runs/$run/exports")->assertOk()->assertJsonPath('export.by', $this->emp('omar'));
        $this->assertSame(2, PayrollExport::query()->where('run_id', $run)->count());

        $this->assertEquals($before, DB::table('payroll_runs')->where('id', $run)->first());
        $this->assertEquals($payslip, DB::table('payslips')->where('id', $this->id('ps-run-2-emp-ali'))->first());
        $this->assertSame(1, \App\Models\PayrollRun::query()->where('period_id', $this->id('pp-2'))->count());

        // The correction path: an adjustment in the next period linked to the original component.
        $original = $this->componentId('ali', 0, 'run-2');
        $line = $this->postApi('/payroll-lines/'.$this->lineId('ali').'/components', [
            'category' => 'ADJUSTMENT', 'amount' => '750', 'description' => 'Underpaid base in the paid period', 'evidence' => 'COR-9', 'correctionOf' => $original,
        ])->assertOk();
        $this->assertSame($original, collect($line->json('components'))->last()['correctionOf']);
    }
}
