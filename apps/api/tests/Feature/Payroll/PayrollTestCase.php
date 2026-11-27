<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditEvent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Seeders\Demo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shared helpers for the payroll feature tests. The seeded run "run-1" (previous month) is
 * UNDER_REVIEW at version 3 with three blocking exceptions; "run-2" (two months ago) is PAID.
 */
abstract class PayrollTestCase extends TestCase
{
    protected const OWNER_NOTE = 'Single-owner organization: line checked against the signed contract by the payroll officer.';

    protected function payrollRun(string $key = 'run-1'): PayrollRun
    {
        return PayrollRun::query()->withoutGlobalScopes()->findOrFail($this->id($key));
    }

    protected function period(string $key): PayrollPeriod
    {
        return PayrollPeriod::query()->withoutGlobalScopes()->findOrFail($this->id($key));
    }

    protected function lineId(string $persona, string $run = 'run-1'): string
    {
        return $this->id("$run-emp-$persona");
    }

    protected function line(string $persona, string $run = 'run-1'): PayrollLine
    {
        return PayrollLine::query()->withoutGlobalScopes()->findOrFail($this->lineId($persona, $run));
    }

    protected function componentId(string $persona, int $n, string $run = 'run-1'): string
    {
        return $this->id("$run-emp-$persona-c$n");
    }

    /**
     * Payroll reads daily_attendance and overtime_requests that other domains write. Tests own those
     * inputs: clear whatever the seeder materialized for the period, then insert what the case needs.
     */
    protected function quietPeriod(string $key): PayrollPeriod
    {
        $period = $this->period($key);
        [$start, $end] = [$period->start_date->toDateString(), $period->end_date->toDateString()];
        DB::table('daily_attendance')->whereDate('business_date', '>=', $start)->whereDate('business_date', '<=', $end)->delete();
        DB::table('overtime_requests')->whereDate('date', '>=', $start)->whereDate('date', '<=', $end)->delete();

        return $period;
    }

    protected function attendance(string $persona, string $date, int $scheduled, int $credited, array $extra = []): void
    {
        DB::table('daily_attendance')->insert($extra + [
            'id' => (string) Str::uuid7(), 'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'business_date' => $date,
            'scheduled_minutes' => $scheduled, 'credited_minutes' => $credited, 'tracked_minutes' => 0, 'overtime_minutes' => 0, 'break_minutes' => 0,
            'status' => 'PRESENT', 'provisional' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function overtime(string $persona, string $date, array $extra = []): string
    {
        $id = (string) Str::uuid7();
        DB::table('overtime_requests')->insert($extra + [
            'id' => $id, 'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'date' => $date, 'requested_minutes' => 120,
            'actual_minutes' => 120, 'approved_minutes' => 120, 'reason' => 'Test overtime', 'status' => 'PAYROLL_VALIDATED', 'approval_to_work' => true,
            'rate_basis' => 'FULL_RATE', 'multiplier' => '1.5', 'unscheduled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    protected function profile(string $persona, string $from, ?string $to, string $basis, string $rate, array $extra = []): string
    {
        $id = (string) Str::uuid7();
        DB::table('compensation_profiles')->insert($extra + [
            'id' => $id, 'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona), 'effective_from' => $from, 'effective_to' => $to,
            'basis' => $basis, 'base_rate' => $rate, 'currency' => 'PKR', 'proration' => 'CALENDAR_DAY', 'policy_version' => 1,
            'approved_by' => $this->emp('ayesha'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Explicit, time-boxed capability grant (specification section 3). */
    protected function grant(string $persona, string $permission): void
    {
        DB::table('capability_grants')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => Demo::org(), 'user_id' => $this->usr($persona), 'permission' => $permission.':organization',
            'valid_from' => now()->subDays(2)->toDateString(), 'reason' => 'Test grant', 'emergency' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function approvalBody(?PayrollRun $run = null, array $override = []): array
    {
        $run ??= $this->payrollRun();

        return $override + ['inputHash' => $run->input_hash, 'reauthenticationProof' => 'session', 'reason' => 'Reviewed register, exceptions and owner line exception.'];
    }

    /**
     * Resolve the three seeded exceptions of run-1 through the API: the owner approves the two
     * proposed components (which returns the run to Draft), payroll re-submits, and the owner records
     * the exception for their own line.
     */
    protected function makeRun1Approvable(): PayrollRun
    {
        $this->quietPeriod('pp-1');
        $runId = $this->id('run-1');
        $this->as('ayesha')->postApi('/payroll-components/'.$this->componentId('fatima', 1).'/decision', ['decision' => 'APPROVE'])->assertOk();
        $this->postApi('/payroll-components/'.$this->componentId('usman', 1).'/decision', ['decision' => 'APPROVE'])->assertOk();
        $this->as('omar')->postApi("/payroll-runs/$runId/submit-review", [], $this->ifMatch($this->payrollRun()->version))->assertOk();
        $this->as('ayesha')->postApi("/payroll-runs/$runId/owner-exception", ['employeeId' => $this->emp('ayesha'), 'reason' => self::OWNER_NOTE])
            ->assertOk()->assertJsonPath('exceptionCount', 0)->assertJsonPath('run.state', 'UNDER_REVIEW');

        return $this->payrollRun();
    }

    /** Owner approval of run-1; returns the approve response body. Leaves the session signed in as the owner. */
    protected function lockRun1(): array
    {
        $run = $this->makeRun1Approvable();

        return $this->as('ayesha')->postApi("/payroll-runs/{$run->id}/approve", $this->approvalBody($run), $this->ifMatch($run->version))->assertOk()->json();
    }

    protected function audited(string $action, ?string $targetId = null, string $result = 'SUCCESS'): bool
    {
        return AuditEvent::query()->withoutGlobalScopes()->where('action', $action)->where('result', $result)
            ->when($targetId !== null, fn ($q) => $q->where('target_id', $targetId))->exists();
    }

    /** Independent expected value: exact quotient rounded half-up to minor units. */
    protected function prorated(string $rate, int $numerator, int $denominator): string
    {
        return (string) BigDecimal::of($rate)->multipliedBy($numerator)->dividedBy($denominator, 2, RoundingMode::HalfUp);
    }

    /** @return array<string,mixed> the line of one employee in a RunDetail payload */
    protected function lineOf(array $detail, string $persona): array
    {
        foreach ($detail['lines'] as $line) {
            if ($line['employeeId'] === $this->emp($persona)) {
                return $line;
            }
        }
        $this->fail("No payroll line for $persona.");
    }
}
