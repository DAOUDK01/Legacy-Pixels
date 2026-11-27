<?php

namespace App\Domain\Payroll;

use App\Models\PayComponent;
use App\Models\PayrollApproval;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Money;
use App\Support\Notifier;
use App\Support\PayrollHash;
use App\Support\Versioning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Owner approval of an exact payroll batch (specification sections 14 and 24).
 *
 * In ONE transaction with the run row locked the server verifies: owner capability, an independent
 * preparer, fresh re-authentication, the current input hash against both the stored hash and the hash
 * the owner reviewed, zero unresolved blocking exceptions and the currency totals. It then locks the
 * run, inserts the immutable approval (unique per run) and the payslip snapshots atomically.
 * A duplicate request returns the same approval and never locks twice. No payment is initiated.
 */
final class ApprovalService
{
    private const REAUTH_MESSAGE = 'Re-authenticate within the last 10 minutes to approve payroll.';

    /** @return array{run:array,approval:array} */
    public function approve(Request $request, string $id, string $inputHash, string $proof, string $reason): array
    {
        Authz::require('payroll.approve');

        // Separation of duties: a refused attempt by the preparer is kept in the audit trail.
        $peek = PayrollRuns::visible($id);
        if ($peek->state === 'UNDER_REVIEW' && RunPresenter::isPreparer($peek)) {
            Audit::denied('payroll.run.approve', 'PayrollRun', $peek->id, 'Preparer attempted to approve their own batch');
            Api::forbidden('The preparer of a payroll batch cannot approve it.');
        }

        $outcome = DB::transaction(function () use ($request, $id, $inputHash, $proof, $reason): array {
            $run = PayrollRuns::visible($id, true);

            // Duplicate approval of the same batch: same result, the run is not locked twice.
            $existing = PayrollApproval::query()->where('run_id', $run->id)->first();
            if ($existing !== null && $run->state !== 'UNDER_REVIEW' && hash_equals($existing->input_hash, $inputHash)) {
                return ['ok' => ['run' => $run->toApi(), 'approval' => $existing->toSummary()]];
            }

            Versioning::check($request, $run, true);
            if ($run->state !== 'UNDER_REVIEW') {
                Api::invalidTransition('Only a run under review can be approved.');
            }
            if (RunPresenter::isPreparer($run)) {
                Api::forbidden('The preparer of a payroll batch cannot approve it.');
            }
            if ($proof === '') {
                Api::fail(401, 'REAUTH_REQUIRED', self::REAUTH_MESSAGE);
            }
            Authz::requireReauth();
            if (! hash_equals((string) $run->input_hash, $inputHash)) {
                Api::fail(409, 'VERSION_CONFLICT', 'Payroll inputs changed since you reviewed them. Review the new totals and hash.', ['latest' => $run->toApi()]);
            }
            if (mb_strlen($reason) < 3) {
                Api::validation(['reason' => 'Record your approval note.']);
            }

            // Re-derive everything from the stored inputs; never trust the hash or exceptions on file.
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($run->period_id);
            $state = RunState::recompute($run, $period);
            if (! hash_equals((string) $run->input_hash, $inputHash)) {
                // A line changed without going through review: the pending approval is void.
                $run->state = 'DRAFT';
                Versioning::bump($run);
                $run->save();
                Audit::log('payroll.run.approval_invalidated', 'PayrollRun', $run->id, ['reason' => 'Inputs changed since review', 'after' => ['inputHash' => $run->input_hash]]);

                return ['conflict' => $run->toApi()];
            }
            if ($run->isDirty()) {
                $run->save();
            }
            if ($state['count'] > 0) {
                $shown = array_slice($state['exceptions'], 0, 3);

                return ['blocked' => "Resolve {$state['count']} blocking exception(s) first: ".implode('; ', $shown).($state['count'] > 3 ? '…' : '')];
            }

            // Invalid owner separation: nobody approves a batch containing their own pay without a recorded exception.
            $me = Ctx::employeeId();
            if ($me !== null && ! $run->hasOwnerException($me) && $state['lines']->contains(fn (PayrollLine $l) => $l->employee_id === $me)) {
                return ['blocked' => 'Your own payroll line is part of this batch. Record an explicit exception for it, or have another owner approve.'];
            }

            // Currency totals: one currency for the whole batch, totals equal to the sum of the displayed lines.
            $totals = PayrollHash::totals($run, $period->currency);
            if (($run->totals['currency'] ?? null) !== $period->currency
                || Money::cmp($totals['net'], Money::sub($totals['gross'], $totals['deductions'])) !== 0
                || Money::cmp($totals['net'], $run->totals['net'] ?? '0') !== 0
                || Money::isNegative($totals['net'])) {
                return ['blocked' => 'Batch totals do not reconcile with the payroll lines. Regenerate the totals and review again.'];
            }

            $session = Ctx::get()->session;
            $approvedAt = now();
            $approval = PayrollApproval::query()->create([
                'run_id' => $run->id,
                'owner_id' => RunPresenter::actorId(),
                'input_hash' => $run->input_hash,
                'totals' => $totals,
                'auth_time' => $session?->auth_time ?? $approvedAt,
                'approved_at' => $approvedAt,
                'reason' => $reason,
            ]);

            $run->state = 'LOCKED';
            $run->locked_at = $approvedAt;
            Versioning::bump($run);
            $run->save();
            $period->state = 'CLOSED';
            $period->save();

            $components = PayComponent::query()->whereIn('line_id', $state['lines']->pluck('id'))->where('status', 'APPROVED')
                ->orderBy('created_at')->orderBy('id')->get()->groupBy('line_id');
            foreach ($state['lines'] as $line) {
                $payslip = Payslip::query()->create([
                    'run_id' => $run->id,
                    'employee_id' => $line->employee_id,
                    'period_label' => $period->label,
                    'currency' => $period->currency,
                    'lines' => ($components[$line->id] ?? collect())->map(fn (PayComponent $c) => [
                        'category' => $c->category, 'description' => $c->description, 'amount' => Money::fixed($c->amount),
                    ])->values()->all(),
                    'gross' => $line->gross,
                    'deductions' => $line->deductions,
                    'net' => $line->net,
                    'approval_id' => $approval->id,
                    'published_at' => $approvedAt,
                ]);
                Notifier::employee($line->employee_id, 'PAYROLL_PUBLISHED', "Payslip published: {$period->label}", 'Your payslip is available in the portal.', "/payslips/{$payslip->id}");
            }

            Audit::log('payroll.run.approve', 'PayrollRun', $run->id, [
                'reason' => $reason,
                'after' => ['approvalId' => $approval->id, 'inputHash' => $run->input_hash, 'net' => $totals['net'], 'currency' => $totals['currency'], 'employees' => $totals['employees']],
            ]);

            return ['ok' => ['run' => $run->toApi(), 'approval' => $approval->toSummary()]];
        });

        // Refreshed exceptions / hash are committed above so the owner sees why approval was refused.
        if (isset($outcome['conflict'])) {
            Api::fail(409, 'VERSION_CONFLICT', 'Payroll inputs changed since you reviewed them.', ['latest' => $outcome['conflict']]);
        }
        if (isset($outcome['blocked'])) {
            Api::policyBlocked($outcome['blocked']);
        }

        return $outcome['ok'];
    }
}
