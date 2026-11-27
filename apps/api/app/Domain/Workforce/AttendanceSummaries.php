<?php

namespace App\Domain\Workforce;

use App\Models\DailyAttendance;
use App\Models\Employee;
use App\Models\ShiftInstance;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Daily attendance summaries (specification section 8) — the contract between Workforce and the
 * Performance, Payroll and report domains, which read the materialized `daily_attendance` rows.
 *
 *   eligible scheduled minutes = scheduled paid minutes - approved excused minutes (holiday, leave)
 *   credited presence          = overlap of attendance with the eligible schedule, excluding unpaid
 *                                breaks, clipped at eligibility
 *   approved overtime          = kept separately (payroll-validated minutes only)
 *   grace                      = affects the late status only, never the worked minutes
 *
 * A missing checkout is an incomplete, provisional day: the proposed auto-close (shift end + the
 * attendance policy's `autoCloseHours`) yields a provisional end and a review flag, never approved pay
 * evidence. Attendance events stay authoritative and are never changed; approved corrections are
 * additional CORRECTION events that supersede the original interval.
 */
final class AttendanceSummaries
{
    public const MAX_RANGE_DAYS = 93;

    private const PENDING_CORRECTIONS = ['PROPOSED', 'MANAGER_VALIDATED'];

    /** Pure calculation for one day, shaped like DailyAttendance::toApi(). */
    public function compute(string $employeeId, string $date): array
    {
        $rows = $this->evaluate([$employeeId], $date, $date);

        return $rows[$employeeId][$date]['day'] ?? self::blank($employeeId, $date);
    }

    /**
     * Pure calculation for several employees over a range.
     *
     * @param  list<string>  $employeeIds
     * @return array<string,list<array>> employee id => API-shaped days in ascending date order
     */
    public function computeRange(array $employeeIds, string $from, string $to): array
    {
        $out = [];
        foreach ($this->evaluate($employeeIds, $from, $to) as $employeeId => $days) {
            $out[$employeeId] = array_values(array_map(static fn (array $row) => $row['day'], $days));
        }

        return $out;
    }

    /** Recompute one day and upsert its materialized row. */
    public function recompute(string $employeeId, string $date): DailyAttendance
    {
        $rows = $this->evaluate([$employeeId], $date, $date);
        if (! isset($rows[$employeeId][$date])) {
            throw new \InvalidArgumentException('Unknown employee for attendance recomputation.');
        }
        DB::transaction(fn () => $this->persist($rows, $date, $date));

        return DailyAttendance::query()->where('employee_id', $employeeId)->whereDate('business_date', $date)->firstOrFail();
    }

    /**
     * Recompute and materialize a range. $employeeIds null = every employee of the current organization.
     *
     * @param  list<string>|null  $employeeIds
     * @return int rows written
     */
    public function recomputeRange(?array $employeeIds, string $from, string $to): int
    {
        if ($from > $to) {
            return 0;
        }
        $ids = $employeeIds === null
            ? Employee::query()->orderBy('id')->pluck('id')->all()
            : array_values(array_unique($employeeIds));

        $written = 0;
        foreach (array_chunk($ids, 50) as $chunk) {
            $start = $from;
            while ($start <= $to) {
                $end = min($to, Tz::addDays($start, 61));
                $rows = $this->evaluate($chunk, $start, $end);
                $written += (int) DB::transaction(fn () => $this->persist($rows, $start, $end));
                $start = Tz::addDays($end, 1);
            }
        }

        return $written;
    }

    /**
     * Verified attendance outside the schedule for one day (overtime evidence), or null while the day is
     * not verified (no attendance, still in progress, or only a provisional auto-close).
     *
     * @return array{minutes:int,segments:list<array{date:string,start:string,end:string,minutes:int}>,checkIn:string,checkOut:string}|null
     */
    public function overtimeEvidence(string $employeeId, string $date): ?array
    {
        return $this->evaluate([$employeeId], $date, $date)[$employeeId][$date]['meta']['overtime'] ?? null;
    }

    /**
     * Full evaluation: the API-shaped day plus the internals needed to materialize it.
     *
     * @param  list<string>  $employeeIds
     * @return array<string,array<string,array{day:array,meta:array}>> employee id => date => result
     */
    public function evaluate(array $employeeIds, string $from, string $to): array
    {
        $employeeIds = array_values(array_unique($employeeIds));
        if ($employeeIds === [] || $from > $to) {
            return [];
        }
        $inputs = AttendanceInputs::load($employeeIds, $from, $to);
        $dates = [];
        for ($d = $from; $d <= $to; $d = Tz::addDays($d, 1)) {
            $dates[] = $d;
        }

        $out = [];
        foreach ($employeeIds as $employeeId) {
            $employee = $inputs->employees[$employeeId] ?? null;
            if ($employee === null) {
                continue;
            }
            foreach ($dates as $date) {
                $out[$employeeId][$date] = $this->day($inputs, $employee, $date);
            }
        }

        return $out;
    }

    public static function blank(string $employeeId, string $date): array
    {
        return [
            'employeeId' => $employeeId, 'businessDate' => $date, 'breakMinutes' => 0, 'scheduledMinutes' => 0,
            'creditedMinutes' => 0, 'trackedMinutes' => 0, 'overtimeMinutes' => 0, 'status' => 'OFF', 'provisional' => false, 'flags' => [],
        ];
    }

    /* ------------------------------------------------------------------ the calculation */

    private function day(AttendanceInputs $in, Employee $employee, string $date): array
    {
        $id = $employee->id;
        $now = $in->now;
        $flags = [];
        $inactive = $in->inactiveReason($employee, $date);
        $schedule = $in->scheduleOn($employee, $date);
        $holiday = $in->holidays[$date] ?? null;
        $leave = $in->leaveOn($id, $date);

        // Events attributed to this business date: a window around the scheduled shift (so an overnight
        // shift keeps everything on its start date), or the local calendar day when unscheduled.
        [$windowStart] = $this->window($in, $employee, $date, $schedule);
        $windowStart = max($windowStart, $this->tail($in, $employee, Tz::addDays($date, -1)));
        $windowEnd = max($windowStart, $this->tail($in, $employee, $date));
        $events = $in->eventsBetween($id, $windowStart, $windowEnd);

        $manual = false;
        $skew = false;
        $anomalies = [];
        $intervals = [];   // [in, out|null] from the original (non-correction) events
        $breaks = [];
        $open = null;
        $breakOpen = null;
        $breakMinutes = 0;
        foreach ($events as $e) {
            if ($e['source'] === 'MANUAL') {
                $manual = true;
            }
            if (in_array('CLOCK_SKEW', $e['flags'], true) || ($e['source'] === 'WEB' && abs($e['r'] - $e['t']) > $in->skewSeconds)) {
                $skew = true;
            }
            if ($e['correction'] !== null || $e['source'] === 'CORRECTION') {
                continue; // applied below through the approved correction they belong to
            }
            $t = $e['t'];
            switch ($e['kind']) {
                case 'CHECK_IN':
                    if ($open === null) {
                        $open = $t;
                    } else {
                        $anomalies['Overlapping check-in ignored'] = true;
                    }
                    break;
                case 'CHECK_OUT':
                    if ($open !== null) {
                        if ($breakOpen !== null) {
                            $breaks[] = [$breakOpen, $t];
                            $breakMinutes += (int) round(($t - $breakOpen) / 60);
                            $breakOpen = null;
                        }
                        $intervals[] = [$open, $t];
                        $open = null;
                    } else {
                        $anomalies['Check-out without check-in ignored'] = true;
                    }
                    break;
                case 'BREAK_START':
                    if ($breakOpen === null) {
                        $breakOpen = $t;
                    } else {
                        $anomalies['Duplicate break start ignored'] = true;
                    }
                    break;
                case 'BREAK_END':
                    if ($breakOpen !== null) {
                        $breaks[] = [$breakOpen, $t];
                        $breakMinutes += (int) round(($t - $breakOpen) / 60);
                        $breakOpen = null;
                    }
                    break;
            }
        }
        if ($open !== null) {
            $intervals[] = [$open, null];
        }

        // An approved correction revision replaces the interval; the original events remain for audit.
        $revisionIds = [];
        $pendingCorrection = false;
        $correctedIn = null;
        $correctedOut = null;
        foreach ($in->corrections[$id][$date] ?? [] as $correction) {
            if (in_array($correction->status, self::PENDING_CORRECTIONS, true)) {
                $pendingCorrection = true;
            }
            if ($correction->status !== 'APPROVED') {
                continue;
            }
            $revisionIds[] = $correction->id;
            $linked = $in->correctionEvents[$correction->id] ?? [];
            $correctedIn = $linked['CHECK_IN'] ?? $correction->proposed_check_in?->getTimestamp() ?? $correctedIn;
            $correctedOut = $linked['CHECK_OUT'] ?? $correction->proposed_check_out?->getTimestamp() ?? $correctedOut;
        }
        $orphanOut = null;
        if ($revisionIds !== []) {
            $firstIn = $correctedIn ?? ($intervals[0][0] ?? null);
            $last = $intervals === [] ? null : $intervals[count($intervals) - 1][1];
            $lastOut = $correctedOut ?? $last;
            if ($firstIn !== null) {
                $intervals = [[$firstIn, ($lastOut !== null && $lastOut > $firstIn) ? $lastOut : null]];
            } else {
                $intervals = [];
                $orphanOut = $lastOut;
            }
            $flags[] = 'Corrected (approved revision)';
        }
        if ($pendingCorrection) {
            $flags[] = 'Correction pending';
        }
        if ($manual) {
            $flags[] = 'Manual entry';
        }
        foreach (array_keys($anomalies) as $anomaly) {
            $flags[] = $anomaly;
        }
        if ($skew) {
            $flags[] = 'Clock skew detected';
        }

        $checkIn = $intervals[0][0] ?? null;
        $lastIndex = count($intervals) - 1;
        $checkOut = $lastIndex >= 0 ? $intervals[$lastIndex][1] : $orphanOut;

        if ($breakOpen !== null) {
            if ($date === $in->today) {
                $breakMinutes += max(0, (int) round(($now - $breakOpen) / 60));
            }
            $flags[] = 'Break still open';
        }

        $ts = [
            'scheduledStart' => $schedule['start'] ?? null,
            'scheduledEnd' => $schedule['end'] ?? null,
            'checkIn' => $checkIn,
            'checkOut' => $checkOut,
            'provisionalEnd' => null,
        ];
        $day = [
            'breakMinutes' => $breakMinutes,
            'scheduledMinutes' => 0,
            'creditedMinutes' => 0,
            'trackedMinutes' => $in->tracked[$id][$date] ?? 0,
            'overtimeMinutes' => $in->overtime[$id][$date] ?? 0,
            'status' => 'OFF',
            'provisional' => false,
        ];
        $adjustments = [];
        $fullyExcused = false;

        if ($holiday !== null) {
            // A holiday removes the day from eligibility.
            $day['status'] = 'HOLIDAY';
            $flags[] = $holiday;
            $adjustments['holiday'] = $holiday;
            $fullyExcused = true;
            if ($checkIn !== null) {
                $flags[] = 'Worked on holiday';
            }
        } elseif ($schedule === null) {
            $day['status'] = $checkIn !== null ? 'PRESENT' : 'OFF';
            if ($checkIn !== null) {
                $flags[] = 'Unscheduled attendance';
            }
            if ($inactive !== null) {
                $flags[] = $inactive;
            }
        } else {
            $paid = Shifts::paidMinutes($schedule);
            $eligible = $paid;
            $lateAllowance = $schedule['grace'];
            if ($leave !== null) {
                $excused = $leave['partial'] === null ? $paid : min($leave['partial'], $paid);
                $eligible = $paid - $excused;
                $adjustments['leaveMinutes'] = $excused;
                $adjustments['leaveRequestId'] = $leave['id'];
                // The request records minutes, not a time of day, so an approved partial absence also covers a later start.
                $lateAllowance += $excused;
                $flags[] = $eligible === 0 ? 'Approved leave' : "Partial leave {$leave['partial']}m";
            }
            $day['scheduledMinutes'] = $eligible;

            if ($eligible === 0 && $leave !== null) {
                $day['status'] = 'LEAVE'; // approved excused minutes remove the day from eligibility
                $fullyExcused = true;
            } elseif ($checkIn === null) {
                if ($date > $in->today || $now < $schedule['start'] + $schedule['grace'] * 60) {
                    $day['status'] = 'UNKNOWN';
                    $day['provisional'] = true;
                    $flags[] = $date > $in->today ? 'Future date' : 'Shift not started';
                } elseif ($date === $in->today || $now < $schedule['end']) {
                    $day['status'] = 'ABSENT';
                    $day['provisional'] = true;
                    $flags[] = 'No check-in yet';
                } else {
                    $day['status'] = 'ABSENT';
                }
            } else {
                $effective = $intervals;
                $autoClosed = false;
                $inProgress = false;
                if ($effective[$lastIndex][1] === null) {
                    // Proposed auto-close: a provisional end and a review flag — never an assumed full shift.
                    $autoCloseAt = $schedule['end'] + (int) round($in->autoCloseHours * 3600);
                    if ($now < $autoCloseAt) {
                        $effective[$lastIndex][1] = max($effective[$lastIndex][0], $now);
                        $inProgress = true;
                    } else {
                        $effective[$lastIndex][1] = max($effective[$lastIndex][0], $autoCloseAt);
                        $autoClosed = true;
                        $ts['provisionalEnd'] = $effective[$lastIndex][1];
                        $flags[] = 'Missing checkout — auto-closed at shift end + '.self::hours($in->autoCloseHours).'h (provisional, review required)';
                    }
                }

                $firstIn = $effective[0][0];
                $lastOut = $effective[$lastIndex][1];
                $presence = 0;
                foreach ($effective as [$a, $b]) {
                    $presence += self::overlap($a, $b, $schedule['start'], $schedule['end']);
                }
                $creditBreaks = $breaks;
                if ($breakOpen !== null) {
                    $creditBreaks[] = [$breakOpen, max($breakOpen, $lastOut)]; // a break that never ended is not presence
                }
                $breakInside = 0;
                foreach ($creditBreaks as [$b1, $b2]) {
                    foreach ($effective as [$a, $b]) {
                        $breakInside += self::overlap($b1, $b2, max($a, $schedule['start']), min($b, $schedule['end']));
                    }
                }
                if ($creditBreaks === []) {
                    // The unpaid break is deducted even when it was not recorded; time between two
                    // attendance intervals already counts towards it.
                    $deduct = 0;
                    if ($lastOut - $firstIn > 5 * 3600) {
                        $gaps = (self::overlap($firstIn, $lastOut, $schedule['start'], $schedule['end']) - $presence) / 60;
                        $deduct = max(0, $schedule['unpaid'] - $gaps);
                    }
                } else {
                    $deduct = self::unpaidPortion($breakInside / 60, $schedule['unpaid'], $schedule['paid']);
                }
                $credited = $presence / 60 - $deduct;
                $day['creditedMinutes'] = max(0, min((int) round($credited), $eligible));

                $lateBy = (int) round(($firstIn - $schedule['start']) / 60);
                if ($autoClosed) {
                    $day['status'] = 'INCOMPLETE';
                    $day['provisional'] = true;
                } elseif ($lateBy > $lateAllowance) {
                    $day['status'] = 'LATE';
                    $flags[] = "Late by {$lateBy}m (grace {$schedule['grace']}m)";
                } else {
                    $day['status'] = 'PRESENT';
                }
                if ($inProgress) {
                    $day['provisional'] = true;
                    $flags[] = 'In progress';
                }
            }
        }

        $api = ['employeeId' => $id, 'businessDate' => $date];
        if ($schedule !== null) {
            $api['shiftName'] = $schedule['name'];
        }
        foreach ($ts as $key => $value) {
            if ($value !== null) {
                $api[$key] = self::iso($value);
            }
        }
        $api += $day + ['flags' => $flags];

        return [
            'day' => $api,
            'meta' => [
                'organizationId' => $employee->organization_id,
                'ts' => $ts,
                'schedule' => $schedule,
                'adjustments' => $adjustments,
                'revisionIds' => $revisionIds,
                'overtime' => $this->overtime($in, $intervals, $breaks, $fullyExcused ? null : $schedule),
            ],
        ];
    }

    /**
     * End of the events attributed to a date: the nominal window end, extended to the check-out that
     * closes an interval still open at that point (long overtime past midnight stays on its start date).
     */
    private function tail(AttendanceInputs $in, Employee $employee, string $date): int
    {
        $key = $employee->id.'|'.$date;
        if (isset($in->tailMemo[$key])) {
            return $in->tailMemo[$key];
        }
        [$start, $end] = $this->window($in, $employee, $date, $in->scheduleOn($employee, $date));
        $open = false;
        foreach ($in->eventsBetween($employee->id, $start, $end) as $e) {
            if ($e['correction'] !== null || $e['source'] === 'CORRECTION') {
                continue;
            }
            $open = $e['kind'] === 'CHECK_IN' ? true : ($e['kind'] === 'CHECK_OUT' ? false : $open);
        }
        if ($open) {
            $cap = $end + 12 * 3600;
            $next = $in->scheduleOn($employee, Tz::addDays($date, 1));
            if ($next !== null) {
                $cap = max($end, min($cap, $next['start']));
            }
            foreach ($in->eventsBetween($employee->id, $end, $cap) as $e) {
                if ($e['correction'] !== null || $e['source'] === 'CORRECTION') {
                    continue;
                }
                if ($e['kind'] === 'CHECK_IN') {
                    break; // a new interval started: the open one was abandoned
                }
                if ($e['kind'] === 'CHECK_OUT') {
                    $end = $e['t'] + 1;
                    break;
                }
            }
        }

        return $in->tailMemo[$key] = $end;
    }

    /** @return array{0:int,1:int} half-open UTC window [start, end) of events attributed to the date */
    private function window(AttendanceInputs $in, Employee $employee, string $date, ?array $schedule): array
    {
        $previous = $in->scheduleOn($employee, Tz::addDays($date, -1));
        $next = $in->scheduleOn($employee, Tz::addDays($date, 1));
        if ($schedule !== null) {
            $start = $schedule['start'] - 4 * 3600;
            $end = $schedule['end'] + 6 * 3600;
            if ($previous !== null && $previous['end'] > $start) {
                $start = min($previous['end'], $schedule['start']);
            }
            if ($next !== null && $next['start'] - 4 * 3600 < $end) {
                $end = max($schedule['end'], $next['start'] - 4 * 3600);
            }

            return [$start, $end];
        }

        $start = $in->localMidnight($date);
        $end = $in->localMidnight(Tz::addDays($date, 1));
        if ($previous !== null && $previous['end'] + 6 * 3600 > $start) {
            $start = min($previous['end'] + 6 * 3600, $end); // the tail of an overnight shift belongs to its start date
        }
        if ($next !== null && $next['start'] - 4 * 3600 < $end) {
            $end = max($start, $next['start'] - 4 * 3600);
        }

        return [$start, $end];
    }

    /**
     * Verified attendance outside the eligible schedule, split at local midnight so differing effective
     * wage rates can be applied per segment (section 9). Only closed intervals count.
     */
    private function overtime(AttendanceInputs $in, array $intervals, array $breaks, ?array $schedule): ?array
    {
        if ($intervals === []) {
            return null;
        }
        foreach ($intervals as [, $out]) {
            if ($out === null) {
                return null;
            }
        }
        $pieces = [];
        foreach ($intervals as [$a, $b]) {
            if ($schedule === null) {
                $pieces[] = [$a, $b];

                continue;
            }
            if ($a < $schedule['start']) {
                $pieces[] = [$a, min($b, $schedule['start'])];
            }
            if ($b > $schedule['end']) {
                $pieces[] = [max($a, $schedule['end']), $b];
            }
        }

        $segments = [];
        $total = 0;
        foreach ($pieces as [$a, $b]) {
            if ($b - $a < $in->overtimeBlockMinutes * 60) {
                continue;
            }
            $cursor = $a;
            while ($cursor < $b) {
                $localDate = Tz::businessDate(gmdate('Y-m-d\TH:i:s\Z', $cursor), $in->timezone);
                $segmentEnd = min($b, $in->localMidnight(Tz::addDays($localDate, 1)));
                if ($segmentEnd <= $cursor) {
                    break;
                }
                $seconds = $segmentEnd - $cursor;
                foreach ($breaks as [$b1, $b2]) {
                    $seconds -= self::overlap($b1, $b2, $cursor, $segmentEnd);
                }
                $minutes = max(0, intdiv($seconds, 60));
                if ($minutes > 0) {
                    $segments[] = ['date' => $localDate, 'start' => self::iso($cursor), 'end' => self::iso($segmentEnd), 'minutes' => $minutes];
                    $total += $minutes;
                }
                $cursor = $segmentEnd;
            }
        }

        return [
            'minutes' => $total,
            'segments' => $segments,
            'checkIn' => self::iso($intervals[0][0]),
            'checkOut' => self::iso($intervals[count($intervals) - 1][1]),
        ];
    }

    /** Recorded break time is unpaid up to the unpaid allowance, then paid up to the paid allowance, then unpaid again. */
    private static function unpaidPortion(float $recorded, int $unpaid, int $paid): float
    {
        return $recorded <= $unpaid ? $recorded : $unpaid + max(0, $recorded - $unpaid - $paid);
    }

    private static function overlap(int $a1, int $a2, int $b1, int $b2): int
    {
        return max(0, min($a2, $b2) - max($a1, $b1));
    }

    private static function hours(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
    }

    private static function iso(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s', $timestamp).'.000Z';
    }

    private static function db(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /* ------------------------------------------------------------------ materialization */

    /**
     * Upsert daily_attendance rows (and the resolved shift instances) for an evaluated range.
     * Existing rows are matched on (employee, business date) through the model so the result is the
     * same whichever text form the date was stored in.
     */
    private function persist(array $evaluated, string $from, string $to): int
    {
        $employeeIds = array_keys($evaluated);
        if ($employeeIds === []) {
            return 0;
        }
        $stamp = now()->utc()->format('Y-m-d H:i:s');
        $today = Tz::today();

        $existing = [];
        $rows = DailyAttendance::query()->whereIn('employee_id', $employeeIds)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->get(['id', 'employee_id', 'business_date']);
        foreach ($rows as $row) {
            $existing[$row->employee_id.'|'.$row->business_date->toDateString()] ??= $row->id;
        }
        $instances = [];
        $rows = ShiftInstance::query()->whereIn('employee_id', $employeeIds)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->get(['id', 'employee_id', 'business_date', 'shift_template_id']);
        foreach ($rows as $row) {
            $instances[$row->employee_id.'|'.$row->business_date->toDateString()][$row->shift_template_id] = $row->id;
        }

        $daily = [];
        $shiftRows = [];
        $staleInstances = [];
        foreach ($evaluated as $employeeId => $days) {
            foreach ($days as $date => $result) {
                $day = $result['day'];
                $meta = $result['meta'];
                $key = $employeeId.'|'.$date;
                $organizationId = $meta['organizationId'] ?? Ctx::orgId();
                $daily[] = [
                    'id' => $existing[$key] ?? (string) Str::uuid7(),
                    'organization_id' => $organizationId,
                    'employee_id' => $employeeId,
                    'business_date' => $date,
                    'shift_name' => $day['shiftName'] ?? null,
                    'scheduled_start' => self::db($meta['ts']['scheduledStart']),
                    'scheduled_end' => self::db($meta['ts']['scheduledEnd']),
                    'check_in' => self::db($meta['ts']['checkIn']),
                    'check_out' => self::db($meta['ts']['checkOut']),
                    'provisional_end' => self::db($meta['ts']['provisionalEnd']),
                    'break_minutes' => $day['breakMinutes'],
                    'scheduled_minutes' => $day['scheduledMinutes'],
                    'credited_minutes' => $day['creditedMinutes'],
                    'tracked_minutes' => $day['trackedMinutes'],
                    'overtime_minutes' => $day['overtimeMinutes'],
                    'status' => $day['status'],
                    'provisional' => $day['provisional'],
                    'flags' => json_encode($day['flags'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'source_revision_ids' => json_encode($meta['revisionIds']),
                    'computed_at' => $stamp,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];

                $schedule = $meta['schedule'];
                $known = $instances[$key] ?? [];
                if ($schedule !== null) {
                    $shiftRows[] = [
                        'id' => $known[$schedule['templateId']] ?? (string) Str::uuid7(),
                        'organization_id' => $organizationId,
                        'employee_id' => $employeeId,
                        'business_date' => $date,
                        'shift_template_id' => $schedule['templateId'],
                        'scheduled_start' => self::db($schedule['start']),
                        'scheduled_end' => self::db($schedule['end']),
                        'eligible_minutes' => $day['scheduledMinutes'],
                        'adjustments' => json_encode($meta['adjustments'] + ['schedule' => [
                            'name' => $schedule['name'], 'timezone' => $schedule['timezone'],
                            'localStart' => $schedule['localStart'], 'localEnd' => $schedule['localEnd'],
                            'unpaidBreakMinutes' => $schedule['unpaid'], 'paidBreakMinutes' => $schedule['paid'], 'graceMinutes' => $schedule['grace'],
                        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'schedule_version' => $schedule['version'],
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ];
                    unset($known[$schedule['templateId']]);
                }
                // Derived rows of a schedule that no longer applies to today or a future day are replaced.
                if ($date >= $today) {
                    array_push($staleInstances, ...array_values($known));
                }
            }
        }

        $dailyUpdate = array_values(array_diff(array_keys($daily[0]), ['id', 'organization_id', 'created_at']));
        foreach (array_chunk($daily, 40) as $chunk) {
            DB::table('daily_attendance')->upsert($chunk, ['id'], $dailyUpdate);
        }
        if ($shiftRows !== []) {
            $shiftUpdate = array_values(array_diff(array_keys($shiftRows[0]), ['id', 'organization_id', 'created_at']));
            foreach (array_chunk($shiftRows, 60) as $chunk) {
                DB::table('shift_instances')->upsert($chunk, ['id'], $shiftUpdate);
            }
        }
        foreach (array_chunk($staleInstances, 200) as $chunk) {
            DB::table('shift_instances')->whereIn('id', $chunk)->delete();
        }

        return count($daily);
    }
}
