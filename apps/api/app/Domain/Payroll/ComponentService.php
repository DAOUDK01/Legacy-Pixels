<?php

namespace App\Domain\Payroll;

use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\PolicyVersion;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Money;
use App\Support\Versioning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bonus, overtime, deduction and adjustment lines (specification section 14). Every line carries an
 * amount, category, explanation, evidence, proposer and approver; the approver is never the proposer
 * and never the employee being paid. A proposed line does not count until it is approved, and any
 * change to a line under review invalidates the pending owner approval.
 */
final class ComponentService
{
    public const CATEGORIES = ['BONUS', 'OVERTIME', 'DEDUCTION', 'ADJUSTMENT'];

    private const MONEY = '/^\d{1,14}(\.\d{1,4})?$/';

    /**
     * @param  array<string,mixed>  $input  category, amount, description, evidence, otRateBasis, correctionOf
     */
    public function propose(Request $request, string $lineId, array $input): PayrollLine
    {
        Authz::require('payroll.prepare');

        return DB::transaction(function () use ($request, $lineId, $input): PayrollLine {
            $line = (Str::isUuid($lineId) ? PayrollLine::query()->find($lineId) : null) ?? Api::notFound('Payroll line not found.');
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($line->run_id);
            RunState::assertEditable($run);
            Versioning::check($request, $run);

            $text = static fn (string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
            $category = $text('category');
            $amount = $text('amount');
            $description = $text('description');
            $evidence = $text('evidence');
            $basis = $text('otRateBasis');
            $correctionOf = $text('correctionOf');

            $errors = [];
            if (! in_array($category, self::CATEGORIES, true)) {
                $errors['category'] = 'Choose bonus, overtime, deduction or adjustment.';
            }
            if (preg_match(self::MONEY, $amount) !== 1 || Money::cmp($amount, '0') <= 0) {
                $errors['amount'] = 'Enter a positive amount with up to 4 decimals.';
            }
            if ($description === '') {
                $errors['description'] = 'Explain what this line is for.';
            } elseif (mb_strlen($description) > 255) {
                $errors['description'] = 'Keep the explanation under 255 characters.';
            }
            if ($category === 'DEDUCTION' && mb_strlen($evidence) < 5) {
                $errors['evidence'] = 'Deductions need a documented authorization or basis (e.g. signed authorization reference).';
            }
            if ($category === 'OVERTIME' && ! in_array($basis, ['FULL_RATE', 'PREMIUM_ONLY'], true)) {
                $errors['otRateBasis'] = 'State whether this is full rate or premium only to prevent double counting.';
            }
            if (in_array($category, ['BONUS', 'ADJUSTMENT', 'OVERTIME'], true) && $evidence === '') {
                $errors['evidence'] = 'Reference the evidence or approval for this line.';
            }
            if ($correctionOf !== '' && ! $this->correctionTargetExists($correctionOf)) {
                $errors['correctionOf'] = 'Link the adjustment to an existing payroll line or component.';
            }
            if ($errors) {
                Api::validation($errors);
            }
            // Never assume fines, lateness deductions or damage recovery are permitted (section 14).
            if ($category === 'DEDUCTION' && PolicyVersion::approved('COMPENSATION') === null) {
                Api::policyBlocked('Deductions require an approved compensation policy.');
            }

            $component = PayComponent::query()->create([
                'line_id' => $line->id,
                'category' => $category,
                'description' => $description,
                'amount' => Money::fixed($amount, PayrollCalculator::MINOR_DIGITS),
                'status' => 'PROPOSED',
                'proposed_by' => RunPresenter::actorId(),
                'evidence' => $evidence !== '' ? $evidence : null,
                'correction_of' => $correctionOf !== '' ? $correctionOf : null,
                'ot_rate_basis' => $category === 'OVERTIME' ? $basis : null,
            ]);
            RunState::invalidate($run);
            Audit::log('payroll.component.propose', 'PayrollLine', $line->id, [
                'after' => ['componentId' => $component->id, 'category' => $component->category, 'amount' => $component->amount, 'runId' => $run->id],
            ]);

            return $line->refresh();
        });
    }

    /** Approve or reject a proposed component. */
    public function decide(Request $request, string $componentId, string $decision, string $reason): PayrollLine
    {
        // Callers without any approval capability learn nothing about which component ids exist.
        if (! Authz::can('payroll.approve') && ! Authz::can('overtime.validate')) {
            Api::forbidden('You cannot approve this component.');
        }
        $component = (Str::isUuid($componentId) ? PayComponent::query()->find($componentId) : null) ?? Api::notFound('Component not found.');
        $line = PayrollLine::query()->findOrFail($component->line_id);
        if (! Authz::can('payroll.approve') && $component->category !== 'OVERTIME') {
            Api::forbidden('You cannot approve this component.');
        }
        // Separation of duties; refused attempts stay in the audit trail.
        if (in_array($component->proposed_by, array_filter([Ctx::employeeId(), Ctx::userId()]), true)) {
            Audit::denied('payroll.component.decide', 'PayComponent', $component->id, 'Proposer attempted to decide their own component');
            Api::forbidden('You proposed this line, so someone else must approve it.');
        }
        if ($line->employee_id === Ctx::employeeId()) {
            Audit::denied('payroll.component.decide', 'PayComponent', $component->id, 'Attempt to decide a component of own pay');
            Api::forbidden('You cannot approve components of your own pay.');
        }

        return DB::transaction(function () use ($request, $component, $line, $decision, $reason): PayrollLine {
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($line->run_id);
            RunState::assertEditable($run);
            Versioning::check($request, $run);
            $component->refresh();
            if ($component->status !== 'PROPOSED') {
                Api::invalidTransition('This component was already decided.');
            }
            if (! in_array($decision, ['APPROVE', 'REJECT'], true)) {
                Api::validation(['decision' => 'Approve or reject.']);
            }
            if ($decision === 'REJECT' && mb_strlen($reason) < 3) {
                Api::validation(['reason' => 'Give a reason for rejecting.']);
            }

            $component->forceFill([
                'status' => $decision === 'APPROVE' ? 'APPROVED' : 'REJECTED',
                'approved_by' => RunPresenter::actorId(),
                'decision_reason' => $reason !== '' ? $reason : null,
            ])->save();
            RunState::invalidate($run);
            Audit::log('payroll.component.'.strtolower($decision), 'PayComponent', $component->id, [
                'reason' => $reason !== '' ? $reason : null,
                'after' => ['amount' => $component->amount, 'category' => $component->category, 'runId' => $run->id, 'lineId' => $line->id],
            ]);

            return $line->refresh();
        });
    }

    /** correctionOf links an adjustment to the original line or component (usually in an earlier, locked run). */
    private function correctionTargetExists(string $id): bool
    {
        return Str::isUuid($id) && (PayComponent::query()->whereKey($id)->exists() || PayrollLine::query()->whereKey($id)->exists());
    }
}
