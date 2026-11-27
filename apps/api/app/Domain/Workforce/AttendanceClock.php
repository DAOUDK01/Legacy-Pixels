<?php

namespace App\Domain\Workforce;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Outbox;
use App\Support\Tz;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Explicit check-in/out (specification section 8). Attendance events are append-only; this class is
 * the only writer of non-correction events. It rejects overlapping open intervals, repeated break
 * starts and a check-out before a check-in, never creates a second event for the same idempotency
 * key, and flags clock skew beyond the configured threshold. A web event is never agent evidence:
 * it carries no device.
 */
final class AttendanceClock
{
    public const KINDS = ['CHECK_IN', 'BREAK_START', 'BREAK_END', 'CHECK_OUT'];

    private const STATUS = ['CHECK_IN' => 'WORKING', 'BREAK_END' => 'WORKING', 'BREAK_START' => 'ON_BREAK', 'CHECK_OUT' => 'CHECKED_OUT'];

    /**
     * Current state of the employee's open interval: only events since the last check-in matter.
     *
     * @return array{status:string,events:Collection<int,AttendanceEvent>}
     */
    public function current(string $employeeId): array
    {
        $now = now();
        $events = AttendanceEvent::query()->where('employee_id', $employeeId)
            ->where('occurred_at', '>=', $now->copy()->subHours(20))->where('occurred_at', '<=', $now)
            ->orderBy('occurred_at')->orderBy('received_at')->orderBy('id')->get();

        $lastIn = null;
        foreach ($events as $i => $event) {
            if ($event->kind === 'CHECK_IN') {
                $lastIn = $i;
            }
        }
        $current = $lastIn === null ? collect() : $events->slice($lastIn)->values();
        $last = $current->last();

        return ['status' => $last ? (self::STATUS[$last->kind] ?? 'WORKING') : 'NOT_CHECKED_IN', 'events' => $current];
    }

    /** @return list<string> */
    public static function nextActions(string $status): array
    {
        return match ($status) {
            'WORKING' => ['BREAK_START', 'CHECK_OUT'],
            'ON_BREAK' => ['BREAK_END'],
            default => ['CHECK_IN'],
        };
    }

    public static function transitionError(string $kind, string $status): ?string
    {
        return match ($kind) {
            'CHECK_IN' => in_array($status, ['WORKING', 'ON_BREAK'], true) ? 'You already have an open attendance interval. Check out first.' : null,
            'BREAK_START' => $status === 'ON_BREAK' ? 'A break is already in progress.' : ($status !== 'WORKING' ? 'Check in before starting a break.' : null),
            'BREAK_END' => $status !== 'ON_BREAK' ? 'There is no break in progress.' : null,
            'CHECK_OUT' => in_array($status, ['NOT_CHECKED_IN', 'CHECKED_OUT'], true) ? "You can't check out before checking in."
                : ($status === 'ON_BREAK' ? 'End your break before checking out.' : null),
            default => 'Unknown attendance event.',
        };
    }

    /**
     * Record an event for an employee.
     *
     * @param  array{source?:string,reportedAt?:?\DateTimeInterface,deviceId?:?string,idempotencyKey?:?string,flags?:list<string>}  $opts
     *   reportedAt is the clock of the reporting client/device. For WEB events the server receipt time is
     *   authoritative and a differing client clock only raises the CLOCK_SKEW flag; other sources retain
     *   the device time as the event time next to the independent server receipt.
     * @return array{event:AttendanceEvent,status:string,replayed:bool}
     */
    public function record(string $employeeId, string $kind, array $opts = []): array
    {
        $source = $opts['source'] ?? 'WEB';
        $key = $opts['idempotencyKey'] ?? null;
        $key = $key === null || $key === '' ? null : mb_substr($key, 0, 200);

        return DB::transaction(function () use ($employeeId, $kind, $opts, $source, $key) {
            // The employee row serializes concurrent events so two requests cannot both open an interval.
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first() ?? Api::notFound('Employee not found.');

            if ($key !== null) {
                $existing = AttendanceEvent::query()->where('employee_id', $employee->id)->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return ['event' => $existing, 'status' => $this->current($employee->id)['status'], 'replayed' => true];
                }
            }

            $error = self::transitionError($kind, $this->current($employee->id)['status']);
            if ($error !== null) {
                Api::invalidTransition($error);
            }

            $received = now()->utc()->startOfSecond();
            $reported = isset($opts['reportedAt']) ? Carbon::instance($opts['reportedAt'])->utc() : null;
            $flags = array_values(array_unique($opts['flags'] ?? []));
            $threshold = (int) config('portal.agent.skew_seconds', 120);
            if ($reported !== null && abs($reported->getTimestamp() - $received->getTimestamp()) > $threshold && ! in_array('CLOCK_SKEW', $flags, true)) {
                $flags[] = 'CLOCK_SKEW';
            }
            $occurred = $source === 'WEB' || $reported === null ? $received : $reported->copy()->startOfSecond();

            $event = AttendanceEvent::query()->create([
                'employee_id' => $employee->id,
                'kind' => $kind,
                'occurred_at' => $occurred,
                'received_at' => $received,
                'source' => $source,
                'device_id' => $source === 'WEB' ? null : ($opts['deviceId'] ?? null),
                'idempotency_key' => $key,
                'flags' => $flags,
            ]);
            Audit::log('attendance.'.strtolower($kind), 'AttendanceEvent', $event->id, in_array('CLOCK_SKEW', $flags, true) ? ['reason' => 'Clock skew beyond threshold'] : []);

            // An overnight interval belongs to yesterday's business date, so both days are refreshed.
            $date = Tz::businessDate($occurred);
            Outbox::emit('attendance.recompute', ['employeeId' => $employee->id, 'from' => Tz::addDays($date, -1), 'to' => $date]);

            return ['event' => $event, 'status' => $this->current($employee->id)['status'], 'replayed' => false];
        });
    }
}
