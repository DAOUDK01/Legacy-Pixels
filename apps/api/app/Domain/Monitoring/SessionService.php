<?php

namespace App\Domain\Monitoring;

use App\Models\CoverageGap;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TrackingSession;
use App\Support\Api;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Tracking session state machine (specification section 10):
 * STOPPED -> STARTING -> ACTIVE -> PAUSED or IDLE -> ACTIVE -> STOPPED; OFFLINE is only a flag.
 * Every method must be called inside a database transaction.
 */
final class SessionService
{
    /**
     * Start requires a valid employee and device, an acknowledged current policy and an authorized
     * attendance interval; the kill switch disables new sessions. Fails with 422 POLICY_BLOCKED.
     */
    public static function assertMayStart(Employee $employee): int
    {
        if (MonitoringPolicy::killSwitch()) {
            Api::policyBlocked('Collection is disabled organization-wide.');
        }
        $policy = MonitoringPolicy::approved();
        if ($policy === null || ! MonitoringPolicy::hasAcknowledged($employee->id, $policy->version)) {
            Api::policyBlocked('Acknowledge the current monitoring policy before starting a session.');
        }
        if (! MonitoringPolicy::isCheckedIn($employee->id)) {
            Api::policyBlocked('Check in first. Tracking only runs inside an authorized attendance interval.');
        }

        return $policy->version;
    }

    /** A session may only reference one of the employee's own tasks; the device never browses tasks. */
    public static function resolveTask(?string $taskId, string $employeeId): ?string
    {
        if ($taskId === null || $taskId === '') {
            return null;
        }
        $task = Str::isUuid($taskId) ? Task::query()->find($taskId) : null;
        if ($task === null || ! in_array($employeeId, [$task->assignee_id, $task->reviewer_id], true)) {
            Api::validation(['taskId' => 'Choose one of your own tasks.']);
        }

        return $task->id;
    }

    /**
     * One accepted session per employee: a takeover explicitly closes the prior session, then the
     * new one starts with a fresh lease. The partial unique index is the last line of defence.
     */
    public static function start(Employee $employee, Device $device, int $policyVersion, ?string $taskId, bool $simulated): TrackingSession
    {
        Employee::query()->whereKey($employee->id)->lockForUpdate()->first(); // serialize starts per employee
        $now = now();

        $open = TrackingSession::query()->where('employee_id', $employee->id)->whereNull('ended_at')->lockForUpdate()->get();
        foreach ($open as $prior) {
            self::stop($prior, 'TAKEOVER', $now);
            Audit::log('tracking.session.takeover', 'TrackingSession', $prior->id, ['reason' => 'Closed by a new session for the same employee.']);
        }

        $session = TrackingSession::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $device->id,
            'task_id' => $taskId,
            'state' => 'ACTIVE',
            'offline' => false,
            'simulated' => $simulated,
            'started_at' => $now,
            'authorization_expires_at' => $now->copy()->addMinutes(SessionClock::leaseMinutes()),
            'last_heartbeat_at' => $now,
            'policy_version' => $policyVersion,
            'active_minutes' => 0,
            'idle_minutes' => 0,
            'paused_minutes' => 0,
            'unknown_minutes' => 0,
            'screenshot_count' => 0,
            'pending_uploads' => 0,
        ]);
        Audit::log('tracking.session.start', 'TrackingSession', $session->id);

        return $session;
    }

    /** Pause immediately ends authority for new collection; a real agent learns at its next lease refresh. */
    public static function pause(TrackingSession $session): void
    {
        $now = now();
        SessionClock::refresh($session, $now);
        $session->state = 'PAUSED';
        $session->paused_at = $now;
        $session->save();
    }

    public static function resume(TrackingSession $session): void
    {
        $now = now();
        SessionClock::refresh($session, $now);
        SessionClock::closePause($session, $now);
        $session->state = 'ACTIVE';
        $session->last_heartbeat_at = $now; // the pause is not a reporting outage
        $session->save();
    }

    /**
     * Stop the session. It never ends later than the last instant the agent held authority, so an
     * agent that vanished cannot leave behind presumed working time.
     */
    public static function stop(TrackingSession $session, string $reason, ?CarbonInterface $at = null): void
    {
        if ($session->state === 'STOPPED' && $session->ended_at !== null) {
            return;
        }
        $now = now();
        $end = $at ?? $now;
        if (! $session->simulated && $end->getTimestamp() > ($deadline = SessionClock::authorityDeadline($session))->getTimestamp()) {
            $end = $deadline;
        }
        if ($end->getTimestamp() > $now->getTimestamp()) {
            $end = $now;
        }
        if ($end->getTimestamp() < $session->started_at->getTimestamp()) {
            $end = $session->started_at;
        }

        if ($session->simulated) {
            SessionClock::refresh($session, $end); // settle the running bucket before the state changes
        }
        SessionClock::closePause($session, $end);
        $session->state = 'STOPPED';
        $session->ended_at = $end;
        $session->stop_reason = $reason;
        if (! $session->simulated) {
            SessionClock::refresh($session, $end);
        }
        $session->save();
    }

    /* ------------------------------------------------------------ presentation */

    /** Session with its summary fields, as the portal lists it. */
    public static function row(TrackingSession $session): array
    {
        return self::rows([$session])[0];
    }

    /**
     * @param  iterable<TrackingSession>  $sessions
     * @return list<array<string,mixed>>
     */
    public static function rows(iterable $sessions): array
    {
        $sessions = collect($sessions)->values();
        $names = Employee::withTrashed()->whereIn('id', $sessions->pluck('employee_id')->unique())->pluck('display_name', 'id');
        $hosts = Device::query()->whereIn('id', $sessions->pluck('device_id')->unique())->pluck('hostname', 'id');
        $titles = Task::withTrashed()->whereIn('id', $sessions->pluck('task_id')->filter()->unique())->pluck('title', 'id');
        $gaps = CoverageGap::query()->whereIn('session_id', $sessions->pluck('id'))->get(['session_id'])->countBy('session_id');

        return $sessions->map(static function (TrackingSession $s) use ($names, $hosts, $titles, $gaps) {
            return Api::compact(self::live($s)->toApi() + [
                'employeeName' => $names[$s->employee_id] ?? 'Unknown',
                'deviceHostname' => $hosts[$s->device_id] ?? null,
                'gapCount' => (int) ($gaps[$s->id] ?? 0),
                'taskTitle' => $s->task_id ? ($titles[$s->task_id] ?? null) : null,
            ]);
        })->all();
    }

    /** Counters of a running session are derived as of now; a stopped session keeps its final values. */
    public static function live(TrackingSession $session): TrackingSession
    {
        return $session->isOpen() ? SessionClock::refresh($session) : $session;
    }
}
