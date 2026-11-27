<?php

namespace App\Support;

use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollRun;

/**
 * Deterministic fingerprint of a payroll run's inputs (specification section 14): the owner approves
 * an exact batch hash and totals; any changed line produces a different hash and invalidates a
 * pending approval.
 */
final class PayrollHash
{
    public static function forRun(PayrollRun|string $run): string
    {
        $runId = $run instanceof PayrollRun ? $run->id : $run;
        $lines = PayrollLine::query()->where('run_id', $runId)->orderBy('employee_id')->get();
        $components = PayComponent::query()->whereIn('line_id', $lines->pluck('id'))->orderBy('created_at')->orderBy('id')->get()->groupBy('line_id');

        $canonical = [];
        foreach ($lines as $line) {
            $canonical[] = [
                'employee' => $line->employee_id,
                'profile' => $line->compensation_profile_id,
                'payableMinutes' => (int) $line->payable_minutes,
                'components' => ($components[$line->id] ?? collect())->map(static fn (PayComponent $c) => [
                    $c->category, Money::fixed($c->amount, 4), $c->status, $c->description, $c->ot_rate_basis,
                ])->values()->all(),
            ];
        }

        return 'sha256:'.hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Totals from approved components only, each line rounded to minor units before summing.
     *
     * @return array{gross:string,deductions:string,net:string,currency:string,employees:int}
     */
    public static function totals(PayrollRun|string $run, string $currency): array
    {
        $runId = $run instanceof PayrollRun ? $run->id : $run;
        $lines = PayrollLine::query()->where('run_id', $runId)->get();

        return [
            'gross' => Money::sum($lines->pluck('gross')),
            'deductions' => Money::sum($lines->pluck('deductions')),
            'net' => Money::sum($lines->pluck('net')),
            'currency' => $currency,
            'employees' => $lines->count(),
        ];
    }
}
