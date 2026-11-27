<?php

namespace App\Http\Controllers\V1\Workforce;

use App\Domain\Workforce\AttendanceClock;
use App\Domain\Workforce\AttendanceSummaries;
use App\Domain\Workforce\Shifts;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PolicyVersion;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Attendance screens (specification section 8): the employee's own days, the team/organization view
 * and explicit check-in/out. Summaries are always computed live from the append-only events, so
 * "today" is correct at any moment; the materialized rows serve other domains.
 */
class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceSummaries $summaries, private readonly AttendanceClock $clock) {}

    /** GET /me/attendance?from&to */
    public function mine(Request $request): JsonResponse
    {
        $employee = Ctx::employee() ?? Api::notFound('No employee record is linked to this account.');
        [$from, $to] = $this->range($request);

        return response()->json($this->attendanceFor($employee, $from, $to));
    }

    /** GET /attendance?employeeId&teamId&from&to */
    public function index(Request $request): JsonResponse
    {
        Authz::require('attendance.read');
        [$from, $to] = $this->range($request);

        $employeeId = $request->query('employeeId');
        if (is_string($employeeId) && $employeeId !== '') {
            $employee = Authz::canSeeEmployee('attendance.read', $employeeId) ? Employee::query()->find($employeeId) : null;
            if ($employee === null) {
                Api::notFound('Employee not found.');
            }

            return response()->json($this->attendanceFor($employee, $from, $to));
        }

        $employees = Authz::scopeToEmployees(Employee::query()->where('employment_status', 'ACTIVE'), 'attendance.read', 'id');
        $teamId = $request->query('teamId');
        if (is_string($teamId) && $teamId !== '') {
            $employees->where('team_id', $teamId);
        }
        $ids = $employees->orderBy('employee_code')->orderBy('id')->pluck('id')->all();

        $computed = $this->summaries->computeRange($ids, $from, $to);
        $rows = [];
        foreach ($ids as $id) {
            $days = array_reverse($computed[$id] ?? []);
            $rows[] = ['employeeId' => $id, 'days' => $days, 'totals' => self::totals($days)];
        }

        return response()->json(['from' => $from, 'to' => $to, 'timezone' => Ctx::timezone(), 'rows' => $rows]);
    }

    /** POST /attendance/events {kind, occurredAt?} */
    public function storeEvent(Request $request): JsonResponse
    {
        Authz::require('attendance.event');
        $employee = Ctx::employee() ?? Api::forbidden('Only employees can record attendance.');
        $data = Api::input($request, [
            'kind' => 'nullable|string',
            'occurredAt' => 'nullable|string', // the client clock, used only to detect skew
        ]);
        if (! in_array($data['kind'] ?? null, AttendanceClock::KINDS, true)) {
            Api::validation(['kind' => 'Unknown attendance event.']);
        }
        $reported = null;
        if (! empty($data['occurredAt'])) {
            try {
                $reported = Carbon::parse($data['occurredAt']);
            } catch (\Throwable) {
                Api::validation(['occurredAt' => 'Use an RFC 3339 timestamp.']);
            }
        }
        // Web attendance is allowed only under the configured policy.
        if (PolicyVersion::value('ATTENDANCE', 'webCheckInAllowed', true) === false) {
            Api::policyBlocked('Web check-in is disabled by the attendance policy.');
        }

        $result = $this->clock->record($employee->id, $data['kind'], [
            'source' => 'WEB',
            'reportedAt' => $reported,
            'idempotencyKey' => $request->header('Idempotency-Key'),
        ]);

        return response()->json(['event' => $result['event']->toApi(), 'status' => $result['status']]);
    }

    /* ------------------------------------------------------------------ helpers */

    /** @return array{0:string,1:string} */
    private function range(Request $request): array
    {
        $errors = [];
        $read = function (string $key) use ($request, &$errors): ?string {
            $value = $request->query($key);
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || strtotime($value) === false) {
                $errors[$key] = 'Use a YYYY-MM-DD date.';

                return null;
            }

            return $value;
        };
        $to = $read('to');
        $from = $read('from');
        if ($errors) {
            Api::validation($errors);
        }
        $to ??= Tz::today();
        $from ??= Tz::addDays($to, -13);
        if ($from > $to) {
            Api::validation(['from' => 'Start date must be on or before the end date.']);
        }
        if (Tz::daysBetween($from, $to) >= AttendanceSummaries::MAX_RANGE_DAYS) {
            Api::validation(['from' => 'The range can cover at most '.AttendanceSummaries::MAX_RANGE_DAYS.' days.']);
        }

        return [$from, $to];
    }

    private function attendanceFor(Employee $employee, string $from, string $to): array
    {
        $days = array_reverse($this->summaries->computeRange([$employee->id], $from, $to)[$employee->id] ?? []);
        $current = $this->clock->current($employee->id);

        $today = Tz::today();
        $shifts = new Shifts;
        $shift = null;
        if ($employee->employment_status === 'ACTIVE') {
            $scheduled = $shifts->scheduleFor($employee->id, $employee->team_id, $today);
            if ($scheduled !== null) {
                $shift = ['name' => $scheduled['name'], 'start' => gmdate('Y-m-d\TH:i:s', $scheduled['start']).'.000Z', 'end' => gmdate('Y-m-d\TH:i:s', $scheduled['end']).'.000Z'];
            } elseif ($assigned = $shifts->assignedTemplate($employee->id, $employee->team_id, $today)) {
                $shift = ['name' => $assigned->name]; // not scheduled today
            }
        }

        return [
            'employeeId' => $employee->id,
            'from' => $from,
            'to' => $to,
            'timezone' => Ctx::timezone(),
            'days' => $days,
            'today' => array_filter([
                'status' => $current['status'],
                'events' => Api::list($current['events']),
                'shift' => $shift,
                'nextActions' => AttendanceClock::nextActions($current['status']),
            ], static fn ($value) => $value !== null),
            'totals' => self::totals($days),
        ];
    }

    /** @param list<array> $days */
    private static function totals(array $days): array
    {
        $totals = ['scheduledMinutes' => 0, 'creditedMinutes' => 0, 'trackedMinutes' => 0, 'overtimeMinutes' => 0, 'late' => 0, 'absent' => 0, 'incomplete' => 0];
        foreach ($days as $day) {
            $totals['scheduledMinutes'] += $day['scheduledMinutes'];
            $totals['creditedMinutes'] += $day['creditedMinutes'];
            $totals['trackedMinutes'] += $day['trackedMinutes'];
            $totals['overtimeMinutes'] += $day['overtimeMinutes'];
            $totals['late'] += $day['status'] === 'LATE' ? 1 : 0;
            $totals['absent'] += $day['status'] === 'ABSENT' && ! $day['provisional'] ? 1 : 0;
            $totals['incomplete'] += $day['status'] === 'INCOMPLETE' ? 1 : 0;
        }

        return $totals;
    }
}
