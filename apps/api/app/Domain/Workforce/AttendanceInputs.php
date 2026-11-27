<?php

namespace App\Domain\Workforce;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PolicyVersion;
use App\Models\ShiftInstance;
use App\Models\TrackingSession;
use App\Support\Ctx;
use App\Support\Tz;

/**
 * Everything the daily attendance calculation needs for a set of employees and a date range, loaded
 * with a fixed number of queries so ranges (team views, nightly recomputation, the demo seeder) do not
 * issue queries per day. Internal to the Workforce domain.
 */
final class AttendanceInputs
{
    public string $timezone;

    public string $today;

    /** Current instant as a unix timestamp. */
    public int $now;

    public float $autoCloseHours = 2.0;

    public int $skewSeconds = 120;

    /** Contiguous out-of-schedule blocks shorter than this are not counted as overtime evidence. */
    public int $overtimeBlockMinutes = 15;

    public Shifts $shifts;

    /** @var array<string,Employee> */
    public array $employees = [];

    /** @var array<string,list<array{id:string,t:int,r:int,kind:string,source:string,correction:?string,flags:list<string>}>> */
    public array $events = [];

    /** @var array<string,array<string,list<AttendanceCorrection>>> employee => date => corrections */
    public array $corrections = [];

    /** @var array<string,array<string,int>> correction id => kind => unix time of the inserted event */
    public array $correctionEvents = [];

    /** @var array<string,string> date => holiday name */
    public array $holidays = [];

    /** @var array<string,list<array{id:string,start:string,end:string,partial:?int}>> */
    public array $leaves = [];

    /** @var array<string,array<string,int>> employee => date => approved payable overtime minutes */
    public array $overtime = [];

    /** @var array<string,array<string,int>> employee => date => tracked minutes */
    public array $tracked = [];

    /** @var array<string,array<string,array>> employee => date => frozen schedule of a past shift instance */
    public array $instances = [];

    /** @var array<string,int> end of the event window per employee|date (see AttendanceSummaries::tail) */
    public array $tailMemo = [];

    /** @var array<string,?array> */
    private array $scheduleMemo = [];

    /** @var array<string,int> */
    private array $midnightMemo = [];

    /** @param list<string> $employeeIds */
    public static function load(array $employeeIds, string $from, string $to): self
    {
        $in = new self;
        $in->timezone = Ctx::timezone();
        $in->today = Tz::today($in->timezone);
        $in->now = now()->getTimestamp();
        $in->shifts = new Shifts;

        $hours = PolicyVersion::value('ATTENDANCE', 'autoCloseHours', 2);
        $in->autoCloseHours = is_numeric($hours) && (float) $hours >= 0 ? (float) $hours : 2.0;
        $skew = PolicyVersion::value('ATTENDANCE', 'clockSkewSeconds', config('portal.agent.skew_seconds', 120));
        $in->skewSeconds = is_numeric($skew) && (int) $skew > 0 ? (int) $skew : 120;
        $block = PolicyVersion::value('OVERTIME', 'minimumBlockMinutes', 15);
        $in->overtimeBlockMinutes = is_numeric($block) && (int) $block >= 0 ? (int) $block : 15;

        $in->employees = Employee::query()->whereIn('id', $employeeIds)->get()->keyBy('id')->all();
        $ids = array_keys($in->employees);
        if ($ids === []) {
            return $in;
        }

        // Events: a generous UTC window around the range (shift timezones may differ from the organization's).
        $lo = Tz::zonedToUtc(Tz::addDays($from, -2), '00:00', $in->timezone);
        $hi = Tz::zonedToUtc(Tz::addDays($to, 3), '00:00', $in->timezone);
        $rows = AttendanceEvent::query()->whereIn('employee_id', $ids)
            ->where('occurred_at', '>=', $lo)->where('occurred_at', '<', $hi)
            ->orderBy('occurred_at')->orderBy('received_at')->orderBy('id')
            ->get(['id', 'employee_id', 'kind', 'occurred_at', 'received_at', 'source', 'correction_id', 'flags']);
        foreach ($rows as $e) {
            $in->events[$e->employee_id][] = [
                'id' => $e->id,
                't' => $e->occurred_at->getTimestamp(),
                'r' => ($e->received_at ?? $e->occurred_at)->getTimestamp(),
                'kind' => $e->kind,
                'source' => $e->source,
                'correction' => $e->correction_id,
                'flags' => $e->flags ?? [],
            ];
        }

        $approvedIds = [];
        $corrections = AttendanceCorrection::query()->whereIn('employee_id', $ids)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->orderBy('revision')->orderBy('hr_decision_at')->orderBy('created_at')->orderBy('id')->get();
        foreach ($corrections as $c) {
            $in->corrections[$c->employee_id][$c->business_date->toDateString()][] = $c;
            if ($c->status === 'APPROVED') {
                $approvedIds[] = $c->id;
            }
        }
        foreach (array_chunk($approvedIds, 200) as $chunk) {
            $linked = AttendanceEvent::query()->whereIn('correction_id', $chunk)->orderBy('created_at')->orderBy('id')
                ->get(['correction_id', 'kind', 'occurred_at']);
            foreach ($linked as $e) {
                $in->correctionEvents[$e->correction_id][$e->kind] = $e->occurred_at->getTimestamp();
            }
        }

        foreach (Holiday::query()->whereDate('date', '>=', Tz::addDays($from, -1))->whereDate('date', '<=', Tz::addDays($to, 1))->get() as $h) {
            $in->holidays[$h->date->toDateString()] = $h->name;
        }

        $leaves = LeaveRequest::query()->whereIn('employee_id', $ids)->where('status', 'APPROVED')
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->orderBy('created_at')->orderBy('id')->get();
        foreach ($leaves as $l) {
            $in->leaves[$l->employee_id][] = [
                'id' => $l->id,
                'start' => $l->start_date->toDateString(),
                'end' => $l->end_date->toDateString(),
                'partial' => $l->partial_minutes ? (int) $l->partial_minutes : null,
            ];
        }

        $overtime = OvertimeRequest::query()->whereIn('employee_id', $ids)->where('status', 'PAYROLL_VALIDATED')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['employee_id', 'date', 'approved_minutes']);
        foreach ($overtime as $o) {
            $date = $o->date->toDateString();
            $in->overtime[$o->employee_id][$date] = ($in->overtime[$o->employee_id][$date] ?? 0) + (int) ($o->approved_minutes ?? 0);
        }

        // Tracked time is separate evidence; it is linked to the day for display only.
        $sessions = TrackingSession::query()->whereIn('employee_id', $ids)
            ->where('started_at', '>=', Tz::zonedToUtc($from, '00:00', $in->timezone))
            ->where('started_at', '<', Tz::zonedToUtc(Tz::addDays($to, 1), '00:00', $in->timezone))
            ->get(['employee_id', 'started_at', 'active_minutes', 'idle_minutes']);
        foreach ($sessions as $s) {
            $date = Tz::businessDate($s->started_at, $in->timezone);
            $in->tracked[$s->employee_id][$date] = ($in->tracked[$s->employee_id][$date] ?? 0) + (int) $s->active_minutes + (int) $s->idle_minutes;
        }

        // Past days keep the schedule that was resolved when they were materialized.
        $lastPast = min($to, Tz::addDays($in->today, -1));
        if ($from <= $lastPast) {
            $instances = ShiftInstance::query()->whereIn('employee_id', $ids)
                ->whereDate('business_date', '>=', Tz::addDays($from, -1))->whereDate('business_date', '<=', $lastPast)
                ->orderBy('updated_at')->orderBy('id')->get();
            foreach ($instances as $instance) {
                $snapshot = $instance->adjustments['schedule'] ?? null;
                if (! is_array($snapshot) || ! isset($snapshot['localStart'], $snapshot['localEnd'], $snapshot['timezone'])) {
                    continue;
                }
                $start = $instance->scheduled_start->getTimestamp();
                $end = $instance->scheduled_end->getTimestamp();
                $in->instances[$instance->employee_id][$instance->business_date->toDateString()] = [
                    'templateId' => $instance->shift_template_id,
                    'name' => (string) ($snapshot['name'] ?? 'Shift'),
                    'timezone' => (string) $snapshot['timezone'],
                    'localStart' => (string) $snapshot['localStart'],
                    'localEnd' => (string) $snapshot['localEnd'],
                    'unpaid' => (int) ($snapshot['unpaidBreakMinutes'] ?? 0),
                    'paid' => (int) ($snapshot['paidBreakMinutes'] ?? 0),
                    'grace' => (int) ($snapshot['graceMinutes'] ?? 0),
                    'version' => (int) $instance->schedule_version,
                    'start' => $start,
                    'end' => $end,
                    'span' => max(0, intdiv($end - $start, 60)),
                    'frozen' => true,
                ];
            }
        }

        return $in;
    }

    /** Why an employee is not expected to attend on a date, or null when they are employable. */
    public function inactiveReason(Employee $employee, string $date): ?string
    {
        $start = $employee->start_date?->toDateString();
        $end = $employee->end_date?->toDateString();
        if ($start !== null && $date < $start) {
            return 'Before employment start date';
        }
        if ($end !== null && $date > $end) {
            return 'After employment end date';
        }

        return match ($employee->employment_status) {
            'INVITED' => 'Employment not started',
            'SUSPENDED' => 'Employment suspended',
            'OFFBOARDED' => $end === null ? 'Employment ended' : null,
            default => null,
        };
    }

    /** Resolved schedule for the employee on a date (frozen instance for past days, otherwise live). */
    public function scheduleOn(Employee $employee, string $date): ?array
    {
        $key = $employee->id.'|'.$date;
        if (array_key_exists($key, $this->scheduleMemo)) {
            return $this->scheduleMemo[$key];
        }
        $schedule = null;
        if ($this->inactiveReason($employee, $date) === null) {
            $schedule = $this->instances[$employee->id][$date]
                ?? $this->shifts->scheduleFor($employee->id, $employee->team_id, $date);
        }

        return $this->scheduleMemo[$key] = $schedule;
    }

    /** Start of the business date in the organization timezone, as a unix timestamp. */
    public function localMidnight(string $date): int
    {
        return $this->midnightMemo[$date] ??= Tz::zonedToUtc($date, '00:00', $this->timezone)->getTimestamp();
    }

    /** Approved leave covering the date; a full-day request wins over a partial one. */
    public function leaveOn(string $employeeId, string $date): ?array
    {
        $found = null;
        foreach ($this->leaves[$employeeId] ?? [] as $leave) {
            if ($leave['start'] <= $date && $leave['end'] >= $date) {
                if ($leave['partial'] === null) {
                    return $leave;
                }
                $found ??= $leave;
            }
        }

        return $found;
    }

    /** @return list<array> events of the employee with $from <= occurred < $to, in order */
    public function eventsBetween(string $employeeId, int $from, int $to): array
    {
        $out = [];
        foreach ($this->events[$employeeId] ?? [] as $event) {
            if ($event['t'] >= $to) {
                break;
            }
            if ($event['t'] >= $from) {
                $out[] = $event;
            }
        }

        return $out;
    }
}
