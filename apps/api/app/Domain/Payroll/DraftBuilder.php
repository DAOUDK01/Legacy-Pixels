<?php

namespace App\Domain\Payroll;

use App\Models\CompensationProfile;
use App\Models\DailyAttendance;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\PayComponent;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PolicyVersion;
use App\Support\Api;
use Illuminate\Support\Collection;

/**
 * Generates the lines of a draft run from effective-dated compensation profiles, materialized daily
 * attendance and payroll-validated overtime (specification section 14). The wage profile and the
 * attendance inputs are snapshotted on each line so a locked run can be explained later even if the
 * source records are corrected.
 */
final class DraftBuilder
{
    public function __construct(private readonly PayrollCalculator $calculator) {}

    /**
     * Employees paid in a period: active staff employed at some point in it, plus people offboarded
     * during it (their final payroll line). Suspended and invited records are not paid automatically.
     *
     * @return Collection<int,Employee>
     */
    public function eligibleEmployees(PayrollPeriod $period): Collection
    {
        $start = PayrollCalculator::date($period->start_date);
        $end = PayrollCalculator::date($period->end_date);

        return Employee::query()
            ->whereDate('start_date', '<=', $end)
            ->where(function ($q) use ($start, $end) {
                $q->where(fn ($active) => $active->where('employment_status', 'ACTIVE')
                    ->where(fn ($d) => $d->whereNull('end_date')->orWhereDate('end_date', '>=', $start)))
                    ->orWhere(fn ($left) => $left->where('employment_status', 'OFFBOARDED')
                        ->whereDate('end_date', '>=', $start)->whereDate('end_date', '<=', $end));
            })
            ->orderBy('employee_code')
            ->get();
    }

    /** Approved COMPENSATION policy values that drive the calculation. */
    public static function policy(): array
    {
        $policy = PolicyVersion::approved('COMPENSATION');

        return [
            'proration' => $policy?->config['proration'] ?? null,
            'standardMonthlyMinutes' => $policy?->config['standardMonthlyMinutes'] ?? null,
            'version' => $policy?->version,
        ];
    }

    /**
     * Insert one line per eligible employee. A missing wage profile stops generation (422): a draft
     * with an unpriced employee could never be completed.
     *
     * @return int number of lines created
     */
    public function build(PayrollRun $run, PayrollPeriod $period, string $preparerId): int
    {
        $start = PayrollCalculator::date($period->start_date);
        $end = PayrollCalculator::date($period->end_date);
        $employees = $this->eligibleEmployees($period);
        $ids = $employees->pluck('id')->all();

        $profiles = CompensationProfile::query()->whereIn('employee_id', $ids)
            ->whereDate('effective_from', '<=', $end)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start))
            ->get()->groupBy('employee_id');

        $missing = $employees->filter(function (Employee $e) use ($profiles, $period) {
            [$from, $to] = PayrollCalculator::employedRange($e, $period);

            return PayrollCalculator::segments($profiles[$e->id] ?? collect(), $from, $to) === [];
        });
        if ($missing->isNotEmpty()) {
            Api::policyBlocked('Missing compensation profile for: '.$missing->pluck('display_name')->implode(', ').'.');
        }

        $attendance = DailyAttendance::query()->whereIn('employee_id', $ids)
            ->whereDate('business_date', '>=', $start)->whereDate('business_date', '<=', $end)
            ->get()->groupBy('employee_id');
        $overtime = OvertimeRequest::query()->whereIn('employee_id', $ids)
            ->where('status', 'PAYROLL_VALIDATED')
            ->whereDate('date', '>=', $start)->whereDate('date', '<=', $end)
            ->get()->groupBy('employee_id');
        $policy = self::policy();

        foreach ($employees as $employee) {
            $draft = $this->calculator->draft(
                $employee,
                $period,
                $profiles[$employee->id] ?? collect(),
                $attendance[$employee->id] ?? collect(),
                $overtime[$employee->id] ?? collect(),
                $policy,
            );
            $line = PayrollLine::query()->create([
                'run_id' => $run->id,
                'employee_id' => $employee->id,
                'compensation_profile_id' => $draft['profileId'],
                'wage_snapshot' => $draft['wageSnapshot'],
                'attendance_snapshot' => $draft['attendanceSnapshot'],
                'scheduled_minutes' => $draft['scheduledMinutes'],
                'payable_minutes' => $draft['payableMinutes'],
                'gross' => '0',
                'deductions' => '0',
                'net' => '0',
                'exceptions' => [],
            ]);
            $this->insertComponents($line, $draft['components'], $preparerId);
        }

        return $employees->count();
    }

    /**
     * Base wages follow the approved compensation profile, so they are recorded as approved by the
     * profile's approver. Generated overtime is only a proposal: the owner (or another approver)
     * still decides it, and the preparer never approves a line they generated.
     *
     * @param  list<array<string,mixed>>  $components
     */
    private function insertComponents(PayrollLine $line, array $components, string $preparerId): void
    {
        $at = now();
        $last = count($components) - 1;
        foreach ($components as $i => $component) {
            /** @var CompensationProfile $profile */
            $profile = $component['profile'];
            $base = $component['category'] === 'BASE';
            PayComponent::query()->create([
                'line_id' => $line->id,
                'category' => $component['category'],
                'description' => $component['description'],
                'quantity' => $component['quantity'] ?? null,
                'unit_rate' => $component['unit_rate'] ?? null,
                'amount' => $component['amount'],
                'status' => $base ? 'APPROVED' : 'PROPOSED',
                'proposed_by' => $preparerId,
                'approved_by' => $base ? ($profile->approved_by ?: $preparerId) : null,
                'evidence' => $component['evidence'] ?? ($base ? 'Compensation profile effective '.PayrollCalculator::date($profile->effective_from) : null),
                'ot_rate_basis' => $component['ot_rate_basis'] ?? null,
                // One second apart (never in the future) keeps the stored order, and so the batch hash, deterministic.
                'created_at' => $at->copy()->subSeconds($last - $i),
                'updated_at' => $at,
            ]);
        }
    }
}
