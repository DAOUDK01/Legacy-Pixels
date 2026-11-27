<?php

namespace App\Http\Controllers\V1\Monitoring;

use App\Domain\Monitoring\ActivitySummary;
use App\Domain\Monitoring\Enrollment;
use App\Domain\Monitoring\MonitoringPolicy;
use App\Domain\Monitoring\SessionService;
use App\Http\Controllers\Controller;
use App\Models\CoverageGap;
use App\Models\Device;
use App\Models\Employee;
use App\Models\IdleLabel;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Authorized tracking as the portal sees it (specification sections 10-12): the employee's own
 * status and history, the session controls, idle labels and scoped team summaries. Collection itself
 * belongs to the Windows agent (AgentController).
 */
class TrackingController extends Controller
{
    private const TRANSITIONS = [
        'pause' => ['ACTIVE', 'IDLE'],
        'resume' => ['PAUSED'],
        'stop' => ['ACTIVE', 'IDLE', 'PAUSED', 'STARTING'],
    ];

    public function me(): JsonResponse
    {
        $employeeId = Ctx::employeeId() ?? Api::notFound('No employee record is linked to this account.');
        $approved = MonitoringPolicy::approved();
        $ack = MonitoringPolicy::latestAcknowledgement($employeeId);
        $current = TrackingSession::query()->where('employee_id', $employeeId)->where('state', '!=', 'STOPPED')->orderByDesc('started_at')->first();
        $code = Enrollment::pending($employeeId);

        return response()->json(Api::compact([
            'employeeId' => $employeeId,
            'devices' => Api::list(Device::query()->where('employee_id', $employeeId)->orderBy('created_at')->orderBy('id')->get()),
            'current' => $current ? Arr::except(SessionService::row($current), ['employeeName', 'deviceHostname', 'gapCount']) : null,
            'currentActivity' => $current ? ActivitySummary::forSession($current) : [],
            'policy' => $approved?->toApi(),
            'pendingPolicy' => MonitoringPolicy::pending()?->toApi(),
            'acknowledged' => $approved !== null && $ack !== null && $ack->version >= $approved->version,
            'acknowledgedAt' => Api::ts($ack?->acknowledged_at),
            'checkedIn' => MonitoringPolicy::isCheckedIn($employeeId),
            'enrollmentCode' => $code ? ['code' => $code['code'], 'expiresAt' => Api::ts($code['expiresAt'])] : null,
        ]));
    }

    public function acknowledge(Request $request): JsonResponse
    {
        $data = Api::input($request, ['version' => 'nullable']);
        $employeeId = Ctx::employeeId() ?? Api::forbidden('Only employees acknowledge monitoring policies.');
        $approved = MonitoringPolicy::approved() ?? Api::policyBlocked('No approved monitoring policy exists.');
        if (($data['version'] ?? null) !== $approved->version) {
            Api::fail(409, 'VERSION_CONFLICT', 'The policy changed. Review the latest version before acknowledging.', ['latest' => $approved->toApi()]);
        }

        DB::transaction(function () use ($employeeId, $approved): void {
            MonitoringPolicy::acknowledge($employeeId, $approved);
            Audit::log('policy.acknowledge', 'PolicyVersion', $approved->id);
        });

        return response()->json(['ok' => true]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $me = Ctx::employeeId();
        $employeeId = $request->query('employeeId') ?: $me;
        if (! is_string($employeeId) || $employeeId === '') {
            Api::notFound('No employee selected.');
        }
        if ($employeeId !== $me && ! (Str::isUuid($employeeId) && Authz::can('monitoring.summary.read') && Authz::canSeeEmployee('monitoring.summary.read', $employeeId))) {
            Api::notFound('Employee not found.');
        }
        [$from, $to] = $this->range($request, 13);

        $sessions = $this->between(TrackingSession::query()->where('employee_id', $employeeId), $from, $to)
            ->orderByDesc('started_at')->orderByDesc('id')->get();

        return response()->json(SessionService::rows($sessions));
    }

    public function session(string $id): JsonResponse
    {
        $session = $this->visibleSession($id);
        $isOwn = Authz::isSelf($session->employee_id);
        $evidence = EvidenceController::canSeeEvidence($session->employee_id);
        $row = SessionService::row($session);

        return response()->json([
            'session' => $row,
            'activity' => ActivitySummary::forSession($session),
            'gaps' => Api::list(CoverageGap::query()->where('session_id', $session->id)->orderBy('start_at')->orderBy('id')->get()),
            // Metadata only; an image is fetched one at a time through an audited, reason-bound read.
            'screenshots' => $evidence ? Api::list(Screenshot::query()->where('session_id', $session->id)->orderBy('capture_at')->orderBy('id')->get()) : [],
            'screenshotsVisible' => $evidence,
            'idle' => $isOwn || Authz::can('monitoring.summary.read') ? Api::list(IdleLabel::query()->where('session_id', $session->id)->orderBy('start_at')->orderBy('id')->get()) : [],
            'isOwn' => $isOwn,
        ]);
    }

    /**
     * Employee-visible controls. Pause, resume and stop of the caller's own session always work and
     * reach a real agent at its next lease refresh. `start` (id "new") only exists as a demo
     * simulation of the agent: in production a session starts in the desktop agent.
     */
    public function control(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['action' => 'required|string', 'taskId' => 'nullable|string']);
        $action = $data['action'];
        $employee = Ctx::employee();

        if ($action === 'start') {
            return response()->json($this->startSimulated($employee, $data['taskId'] ?? null));
        }

        $session = DB::transaction(function () use ($id, $action, $employee): TrackingSession {
            $session = (Str::isUuid($id) ? TrackingSession::query()->lockForUpdate()->find($id) : null) ?? Api::notFound('Session not found.');
            if ($employee === null || $session->employee_id !== $employee->id) {
                Api::forbidden('Only the employee can control their own session.');
            }
            if (! isset(self::TRANSITIONS[$action])) {
                Api::validation(['action' => 'Unknown action.']);
            }
            if (! in_array($session->state, self::TRANSITIONS[$action], true)) {
                Api::invalidTransition("Can't $action a session that is ".strtolower($session->state).'.');
            }

            match ($action) {
                'pause' => SessionService::pause($session),
                'resume' => SessionService::resume($session),
                'stop' => SessionService::stop($session, 'EMPLOYEE_STOP'),
            };
            Audit::log("tracking.session.$action", 'TrackingSession', $session->id);

            return $session;
        });

        return response()->json(SessionService::row($session));
    }

    private function startSimulated(?Employee $employee, ?string $taskId): array
    {
        if ($employee === null) {
            Api::forbidden('Only employees can start tracking.');
        }
        if (! config('portal.dev_login')) {
            Api::policyBlocked('Tracking is started from the Legacy Pixels desktop agent on your enrolled device, not from the portal.');
        }
        if (! $employee->isActive()) {
            Api::forbidden('Inactive employees cannot start tracking.');
        }

        return DB::transaction(function () use ($employee, $taskId): array {
            $device = Device::query()->where('employee_id', $employee->id)->where('status', 'ACTIVE')->orderBy('created_at')->orderBy('id')->first()
                ?? Api::policyBlocked('Enroll an active device in the desktop agent first.');
            $policyVersion = SessionService::assertMayStart($employee);
            $session = SessionService::start($employee, $device, $policyVersion, SessionService::resolveTask($taskId, $employee->id), true);

            return SessionService::row($session);
        });
    }

    public function labelIdle(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['label' => 'nullable|string', 'note' => 'nullable|string|max:255']);

        $idle = DB::transaction(function () use ($id, $data): IdleLabel {
            $idle = (Str::isUuid($id) ? IdleLabel::query()->lockForUpdate()->find($id) : null) ?? Api::notFound('Idle interval not found.');
            $ownerId = TrackingSession::query()->whereKey($idle->session_id)->value('employee_id');
            if ($ownerId === null || ! Authz::isSelf($ownerId)) {
                Api::forbidden('Only the employee can label their idle time.');
            }
            $label = $data['label'] ?? null;
            $note = trim((string) ($data['note'] ?? ''));
            if (! in_array($label, ['MEETING', 'OFFLINE_WORK', 'BREAK', 'OTHER'], true)) {
                Api::validation(['label' => 'Choose a label.']);
            }
            if ($label === 'OTHER' && $note === '') {
                Api::validation(['note' => 'Describe the activity.']);
            }
            $idle->forceFill(['label' => $label, 'note' => $note !== '' ? $note : null, 'labelled_by' => Ctx::employeeId()])->save();
            Audit::log('tracking.idle.label', 'IdleInterval', $idle->id);

            return $idle;
        });

        return response()->json($idle->toApi());
    }

    /** Team summaries within the caller's scope. Never images: evidence is a separate capability. */
    public function team(Request $request): JsonResponse
    {
        Authz::require('monitoring.summary.read');
        $visible = Authz::visibleEmployees('monitoring.summary.read');
        if ($visible !== 'all' && count($visible) <= 1 && ! Authz::can('monitoring.summary.read:team') && ! Authz::can('monitoring.summary.read:organization')) {
            Api::forbidden("Team tracking summaries aren't available for your role.");
        }
        [$from, $to] = $this->range($request, 6);
        $teamId = $request->query('teamId');
        if ($teamId !== null && $teamId !== '' && ! Str::isUuid((string) $teamId)) {
            Api::validation(['teamId' => 'Unknown team.']);
        }

        $employees = Employee::query()->where('employment_status', 'ACTIVE')
            ->when($visible !== 'all', fn ($q) => $q->whereIn('id', $visible))
            ->when(Ctx::employeeId() !== null, fn ($q) => $q->where('id', '!=', Ctx::employeeId()))
            ->when($teamId, fn ($q) => $q->where('team_id', $teamId))
            ->orderBy('employee_code')->orderBy('id')->get();
        $ids = $employees->pluck('id');

        $sessions = $this->between(TrackingSession::query()->whereIn('employee_id', $ids), $from, $to)->get()
            ->each(fn (TrackingSession $s) => SessionService::live($s))->groupBy('employee_id');
        $open = TrackingSession::query()->whereIn('employee_id', $ids)->where('state', '!=', 'STOPPED')->pluck('state', 'employee_id');
        $gapsBySession = CoverageGap::query()->whereIn('session_id', $sessions->flatten()->pluck('id'))->get(['session_id'])->countBy('session_id');
        $devices = Device::query()->whereIn('employee_id', $ids)->orderBy('created_at')->orderBy('id')->get()->groupBy('employee_id');

        $rows = $employees->map(function (Employee $e) use ($sessions, $open, $gapsBySession, $devices): array {
            $own = $sessions->get($e->id, collect());
            $sum = fn (string $column): int => (int) $own->sum($column);
            $unknown = $sum('unknown_minutes');
            $total = $sum('active_minutes') + $sum('idle_minutes') + $sum('paused_minutes') + $unknown;
            $mine = $devices->get($e->id, collect());
            $device = $mine->firstWhere('status', 'ACTIVE') ?? $mine->first();

            return Api::compact([
                'employeeId' => $e->id,
                'employeeName' => $e->display_name,
                'liveState' => $open[$e->id] ?? 'NONE',
                'sessions' => $own->count(),
                'activeMinutes' => $sum('active_minutes'),
                'idleMinutes' => $sum('idle_minutes'),
                'pausedMinutes' => $sum('paused_minutes'),
                'unknownMinutes' => $unknown,
                'gaps' => (int) $own->sum(fn (TrackingSession $s) => $gapsBySession[$s->id] ?? 0),
                'device' => $device ? Api::compact([
                    'hostname' => $device->hostname, 'status' => $device->status, 'agentVersion' => $device->agent_version, 'lastSeen' => Api::ts($device->last_seen),
                ]) : null,
            ]) + ['coveragePct' => $total > 0 ? round((($total - $unknown) / $total) * 1000) / 10 : null];
        })->values();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'timezone' => Ctx::timezone(),
            'rows' => $rows,
            // Evidence for other people needs a team- or organization-wide grant; "self" does not count.
            'evidenceAccess' => in_array(Authz::scopeOf('monitoring.evidence.read'), ['organization', 'team'], true),
        ]);
    }

    /* ------------------------------------------------------------ helpers */

    /** A session the caller may see: their own, or one inside their summary scope. Otherwise 404. */
    private function visibleSession(string $id): TrackingSession
    {
        $session = Str::isUuid($id) ? TrackingSession::query()->find($id) : null;
        $visible = $session !== null && (Authz::isSelf($session->employee_id)
            || (Authz::can('monitoring.summary.read') && Authz::canSeeEmployee('monitoring.summary.read', $session->employee_id)));

        return $visible ? $session : Api::notFound('Session not found.');
    }

    /** Business-date range in the organization timezone; `to` defaults to today. @return array{0:string,1:string} */
    private function range(Request $request, int $defaultDays): array
    {
        $errors = [];
        foreach (['from', 'to'] as $key) {
            $value = $request->query($key);
            if ($value !== null && $value !== '' && ! (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false)) {
                $errors[$key] = 'Use YYYY-MM-DD.';
            }
        }
        if ($errors) {
            Api::validation($errors);
        }
        $to = $request->query('to') ?: Tz::today();
        $from = $request->query('from') ?: Tz::addDays($to, -$defaultDays);

        return [$from, $to];
    }

    /** Sessions whose start falls on a business date within [from, to] in the organization timezone. */
    private function between($query, string $from, string $to)
    {
        $tz = Ctx::timezone();

        return $query->where('started_at', '>=', Tz::zonedToUtc($from, '00:00', $tz))
            ->where('started_at', '<', Tz::zonedToUtc(Tz::addDays($to, 1), '00:00', $tz));
    }
}
