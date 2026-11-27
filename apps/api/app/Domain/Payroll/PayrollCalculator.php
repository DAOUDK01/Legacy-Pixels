<?php

namespace App\Domain\Payroll;

use App\Models\CompensationProfile;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Support\Money;
use App\Support\Tz;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Wage arithmetic for one employee and one payroll period (specification section 14).
 *
 * Inputs are effective-dated compensation profiles, materialized daily attendance (integer minutes) and
 * payroll-validated overtime requests. Nothing here reads scores, monitoring or tracking data: no
 * productivity multiplier changes wages and missing monitoring never produces a deduction.
 *
 * Amounts are calculated at high decimal precision, each displayed component is rounded half-up to
 * currency minor units, and totals are sums of the displayed components (see App\Support\Money).
 */
final class PayrollCalculator
{
    /** 21 days x 480 minutes: the portal baseline, used only when neither policy nor attendance sizes a month. */
    public const BASELINE_MONTHLY_MINUTES = 10080;

    public const MINOR_DIGITS = 2;

    /**
     * Rate segments inside [$from, $to]: one per profile, ordered by effective date. When two profiles
     * overlap, the later one wins from its start date so a day is never paid twice (the overlap itself
     * is reported as a blocking exception by RunState).
     *
     * @param  Collection<int,CompensationProfile>  $profiles
     * @return list<array{profile:CompensationProfile,from:string,to:string}>
     */
    public static function segments(Collection $profiles, string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }
        $ordered = $profiles->sortBy(fn (CompensationProfile $p) => self::date($p->effective_from).'|'.$p->id)->values();
        $segments = [];
        foreach ($ordered as $i => $profile) {
            $segFrom = max($from, self::date($profile->effective_from));
            $segTo = min($to, self::date($profile->effective_to) ?? $to);
            $next = $ordered[$i + 1] ?? null;
            if ($next !== null) {
                $segTo = min($segTo, Tz::addDays(max($from, self::date($next->effective_from)), -1));
            }
            if ($segFrom <= $segTo) {
                $segments[] = ['profile' => $profile, 'from' => $segFrom, 'to' => $segTo];
            }
        }

        return $segments;
    }

    /** True when two effective ranges intersect inside [$from, $to]. */
    public static function overlapping(Collection $profiles, string $from, string $to): bool
    {
        $ranges = $profiles
            ->map(fn (CompensationProfile $p) => [max($from, self::date($p->effective_from)), min($to, self::date($p->effective_to) ?? $to)])
            ->filter(fn (array $r) => $r[0] <= $r[1])
            ->sortBy(fn (array $r) => $r[0])
            ->values()->all();
        $furthestEnd = null;
        foreach ($ranges as $range) {
            if ($furthestEnd !== null && $range[0] <= $furthestEnd) {
                return true;
            }
            $furthestEnd = $furthestEnd === null ? $range[1] : max($furthestEnd, $range[1]);
        }

        return false;
    }

    /** Calendar days of [$from, $to] not covered by any profile. */
    public static function uncoveredDays(Collection $profiles, string $from, string $to): int
    {
        if ($from > $to) {
            return 0;
        }
        $covered = 0;
        foreach (self::segments($profiles, $from, $to) as $segment) {
            $covered += self::days($segment['from'], $segment['to']);
        }

        return max(0, self::days($from, $to) - $covered);
    }

    /**
     * Employment dates clamped to the period. The first value is later than the second when the
     * employee was not employed during the period.
     *
     * @return array{0:string,1:string}
     */
    public static function employedRange(Employee $employee, PayrollPeriod $period): array
    {
        $start = self::date($period->start_date);
        $end = self::date($period->end_date);

        return [max($start, self::date($employee->start_date) ?? $start), min($end, self::date($employee->end_date) ?? $end)];
    }

    /**
     * Draft one payroll line.
     *
     * @param  Collection<int,CompensationProfile>  $profiles  profiles overlapping the period
     * @param  Collection<int,\App\Models\DailyAttendance>  $attendance  the employee's rows inside the period
     * @param  Collection<int,\App\Models\OvertimeRequest>  $overtime  PAYROLL_VALIDATED requests inside the period
     * @param  array{proration?:?string,standardMonthlyMinutes?:mixed,version?:?int}  $policy  approved COMPENSATION policy
     * @return array{profileId:?string,components:list<array<string,mixed>>,wageSnapshot:array,attendanceSnapshot:array,scheduledMinutes:int,payableMinutes:int}
     */
    public function draft(Employee $employee, PayrollPeriod $period, Collection $profiles, Collection $attendance, Collection $overtime, array $policy = []): array
    {
        $start = self::date($period->start_date);
        $end = self::date($period->end_date);
        [$from, $to] = self::employedRange($employee, $period);
        $periodDays = self::days($start, $end);
        $segments = self::segments($profiles, $from, $to);

        // Integer minutes per business date.
        $days = [];
        foreach ($attendance as $row) {
            $days[self::date($row->business_date)] = [
                'scheduled' => (int) $row->scheduled_minutes,
                'credited' => (int) $row->credited_minutes,
                'overtime' => (int) $row->overtime_minutes,
                'status' => (string) $row->status,
                'provisional' => (bool) $row->provisional,
            ];
        }
        $validated = $overtime
            ->filter(fn ($o) => (int) $o->approved_minutes > 0)
            ->sortBy(fn ($o) => self::date($o->date).'|'.$o->id)
            ->values();

        // Full-rate overtime minutes are paid by their own component, so they are never also regular minutes.
        $fullRateByDate = [];
        foreach ($validated as $request) {
            if (($request->rate_basis ?: 'FULL_RATE') === 'FULL_RATE') {
                $date = self::date($request->date);
                $fullRateByDate[$date] = ($fullRateByDate[$date] ?? 0) + (int) $request->approved_minutes;
            }
        }
        $excludedFromBase = 0;
        $regular = [];
        $scheduledByDate = [];
        foreach ($days as $date => $d) {
            $beyondSchedule = max(0, $d['credited'] - $d['scheduled']);
            $excluded = min($fullRateByDate[$date] ?? 0, $beyondSchedule);
            $regular[$date] = $d['credited'] - $excluded;
            $scheduledByDate[$date] = $d['scheduled'];
            $excludedFromBase += $excluded;
        }
        $scheduledTotal = array_sum($scheduledByDate);

        // Proration rule: the approved COMPENSATION policy decides; the profile's own rule is the fallback.
        $coveredDays = 0;
        $coveredScheduled = 0;
        foreach ($segments as $segment) {
            $coveredDays += self::days($segment['from'], $segment['to']);
            $coveredScheduled += self::sumBetween($scheduledByDate, $segment['from'], $segment['to']);
        }
        $fullyCovered = $coveredDays === $periodDays;
        $minuteProrationUsable = $scheduledTotal > 0 && ($fullyCovered || $scheduledTotal > $coveredScheduled);

        $components = [];
        $payableMinutes = 0;
        $segmentSnapshots = [];
        $prorationNote = null;
        $multiSegment = count($segments) > 1;

        foreach ($segments as $segment) {
            /** @var CompensationProfile $profile */
            $profile = $segment['profile'];
            $rate = Money::fixed($profile->base_rate, Money::SCALE);
            $range = $segment['from'].' to '.$segment['to'];
            $applied = null;

            if ($profile->basis === 'HOURLY') {
                $minutes = self::sumBetween($regular, $segment['from'], $segment['to']);
                $payableMinutes += $minutes;
                $components[] = [
                    'category' => 'BASE',
                    'description' => 'Approved payable minutes x hourly rate'.($multiSegment ? " ($range)" : ''),
                    'quantity' => $minutes.' min',
                    'unit_rate' => $rate,
                    'amount' => self::ratio($rate, $minutes, 60),
                    'profile' => $profile,
                ];
            } else {
                $rule = in_array($policy['proration'] ?? null, ['CALENDAR_DAY', 'SCHEDULED_PAID_MINUTE'], true) ? $policy['proration'] : $profile->proration;
                $segmentScheduled = self::sumBetween($scheduledByDate, $segment['from'], $segment['to']);
                $payableMinutes += $segmentScheduled;
                if ($rule === 'SCHEDULED_PAID_MINUTE' && $minuteProrationUsable) {
                    $applied = 'SCHEDULED_PAID_MINUTE';
                    [$numerator, $denominator, $unit, $label] = [$segmentScheduled, $scheduledTotal, 'min', 'scheduled-minute'];
                } else {
                    $applied = 'CALENDAR_DAY';
                    [$numerator, $denominator, $unit, $label] = [self::days($segment['from'], $segment['to']), $periodDays, 'days', 'calendar-day'];
                    if ($rule === 'SCHEDULED_PAID_MINUTE') {
                        $prorationNote = 'Scheduled minutes on record cannot size the whole period; calendar-day proration applied.';
                    }
                }
                $full = $numerator === $denominator;
                $component = [
                    'category' => 'BASE',
                    'description' => $full
                        ? "Monthly base ($label proration, full period)"
                        : "Monthly base ($label proration, $numerator of $denominator $unit, $range)",
                    'amount' => self::ratio($rate, $numerator, $denominator),
                    'profile' => $profile,
                ];
                if (! $full) {
                    $component['quantity'] = "$numerator/$denominator $unit";
                    $component['unit_rate'] = $rate;
                }
                $components[] = $component;
            }

            $segmentSnapshots[] = array_filter([
                'profileId' => $profile->id,
                'from' => $segment['from'],
                'to' => $segment['to'],
                'basis' => $profile->basis,
                'baseRate' => $rate,
                'currency' => $profile->currency,
                'proration' => $profile->proration,
                'prorationApplied' => $applied,
                'policyVersion' => (int) $profile->policy_version,
            ], static fn ($v) => $v !== null);
        }

        // Hourly equivalent of a monthly rate for overtime: policy value, else the employee's own schedule.
        $monthlyMinutes = (int) ($policy['standardMonthlyMinutes'] ?? 0);
        if ($monthlyMinutes <= 0) {
            $monthlyMinutes = ($fullyCovered && $scheduledTotal > 0) ? $scheduledTotal : self::BASELINE_MONTHLY_MINUTES;
        }

        $overtimeSnapshots = [];
        foreach ($validated as $request) {
            $date = self::date($request->date);
            $segment = null;
            foreach ($segments as $candidate) {
                if ($date >= $candidate['from'] && $date <= $candidate['to']) {
                    $segment = $candidate;
                    break;
                }
            }
            if ($segment === null) {
                continue; // no rate in effect that day: surfaced as a missing-profile exception, never guessed
            }
            $profile = $segment['profile'];
            $minutes = (int) $request->approved_minutes;
            $basis = ($request->rate_basis ?: 'FULL_RATE') === 'PREMIUM_ONLY' ? 'PREMIUM_ONLY' : 'FULL_RATE';
            $rawMultiplier = (string) $request->multiplier;
            $multiplier = Money::isValid($rawMultiplier) && ! Money::isNegative($rawMultiplier) ? BigDecimal::of($rawMultiplier) : BigDecimal::one();
            // PREMIUM_ONLY: the minutes are already paid as regular time, so only the premium above 1x is added.
            $factor = $basis === 'FULL_RATE' ? $multiplier : $multiplier->minus(1);
            if ($factor->isNegative()) {
                $factor = BigDecimal::zero();
            }
            $hourly = $profile->basis === 'HOURLY'
                ? Money::fixed($profile->base_rate, Money::SCALE)
                : (string) Money::dec($profile->base_rate)->multipliedBy(60)->dividedBy($monthlyMinutes, Money::SCALE, RoundingMode::HalfUp);
            $amount = (string) Money::dec($profile->base_rate)
                ->multipliedBy($minutes)
                ->multipliedBy($factor)
                ->dividedBy($profile->basis === 'HOURLY' ? 60 : $monthlyMinutes, self::MINOR_DIGITS, RoundingMode::HalfUp);
            $multiplierText = self::plain($multiplier);
            $factorText = self::plain($factor);
            $components[] = [
                'category' => 'OVERTIME',
                'description' => $basis === 'FULL_RATE'
                    ? "Approved overtime $minutes min on $date (full rate x$multiplierText)"
                    : "Approved overtime $minutes min on $date (premium only x$factorText; minutes already in base)",
                'quantity' => $minutes.' min',
                'unit_rate' => $hourly,
                'amount' => $amount,
                'evidence' => $request->id,
                'ot_rate_basis' => $basis,
                'profile' => $profile,
            ];
            $overtimeSnapshots[] = ['id' => $request->id, 'date' => $date, 'approvedMinutes' => $minutes, 'rateBasis' => $basis, 'multiplier' => $multiplierText];
        }

        $last = $segments === [] ? null : $segments[count($segments) - 1]['profile'];
        $unresolved = 0;
        foreach ($days as $d) {
            if ($d['status'] === 'INCOMPLETE' || $d['provisional']) {
                $unresolved++;
            }
        }

        return [
            'profileId' => $last?->id,
            'components' => $components,
            'wageSnapshot' => $last === null ? ['segments' => []] : array_filter([
                'basis' => $last->basis,
                'baseRate' => Money::fixed($last->base_rate, Money::SCALE),
                'currency' => $last->currency,
                'proration' => $last->proration,
                'policyVersion' => $policy['version'] ?? null,
                'monthlyMinutesForOvertime' => $monthlyMinutes,
                'prorationNote' => $prorationNote,
                'segments' => $segmentSnapshots,
            ], static fn ($v) => $v !== null),
            'attendanceSnapshot' => [
                'from' => $start,
                'to' => $end,
                'employedFrom' => $from,
                'employedTo' => $to,
                'days' => count($days),
                'scheduledMinutes' => $scheduledTotal,
                'creditedMinutes' => array_sum(array_column($days, 'credited')),
                'overtimeMinutes' => array_sum(array_column($days, 'overtime')),
                'fullRateOvertimeExcludedFromBase' => $excludedFromBase,
                'unresolvedDays' => $unresolved,
                'overtimeRequests' => $overtimeSnapshots,
            ],
            'scheduledMinutes' => $scheduledTotal,
            'payableMinutes' => $payableMinutes,
        ];
    }

    /** rate x numerator / denominator as an exact quotient, rounded once (half-up) to minor units. */
    public static function ratio(string $rate, int $numerator, int $denominator): string
    {
        if ($denominator <= 0) {
            return Money::fixed('0', self::MINOR_DIGITS);
        }

        return (string) Money::dec($rate)
            ->multipliedBy($numerator)
            ->dividedBy($denominator, self::MINOR_DIGITS, RoundingMode::HalfUp);
    }

    /** Inclusive calendar days. */
    public static function days(string $from, string $to): int
    {
        return $from > $to ? 0 : Tz::daysBetween($from, $to) + 1;
    }

    public static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    /** @param array<string,int> $values minutes keyed by business date */
    private static function sumBetween(array $values, string $from, string $to): int
    {
        $sum = 0;
        foreach ($values as $date => $minutes) {
            if ($date >= $from && $date <= $to) {
                $sum += $minutes;
            }
        }

        return $sum;
    }

    /** "1.50" -> "1.5", "2.00" -> "2". */
    private static function plain(BigDecimal $value): string
    {
        $text = (string) $value;
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' ? '0' : $text;
    }
}
