<?php

namespace App\Http\Controllers\V1\Monitoring;

use App\Domain\Monitoring\Enrollment;
use App\Domain\Monitoring\Ingestion;
use App\Domain\Monitoring\MonitoringPolicy;
use App\Domain\Monitoring\Reconciler;
use App\Domain\Monitoring\SessionClock;
use App\Domain\Monitoring\SessionService;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EnrollmentCode;
use App\Models\MediaAsset;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Device-principal routes used by the Windows agent (specification sections 10-12, 23). The agent
 * authenticates with its bound device credential, can only touch sessions of its own device, and
 * never browses employee, task or payroll data. `enroll` is the only public route: it is
 * authenticated by the single-use enrollment code.
 */
class AgentController extends Controller
{
    private const STOP_REASONS = ['EMPLOYEE_STOP', 'LOCK', 'SLEEP', 'LOGOUT', 'USER_SWITCH', 'SHUTDOWN', 'SPOOL_FULL', 'ERROR'];

    /** Exchange a single-use enrollment code for a device credential, after policy acknowledgement. */
    public function enroll(Request $request): JsonResponse
    {
        $data = Api::input($request, [
            'code' => 'nullable|string|max:64',
            'publicKey' => 'nullable|string|max:8192',
            'acknowledgedPolicyVersion' => 'nullable|integer',
            'hostname' => 'nullable|string|max:255',
            'agentVersion' => 'nullable|string|max:40',
        ]);

        [$device, $credential, $policyVersion] = DB::transaction(function () use ($data): array {
            // No principal yet: the code identifies the employee and, through it, the organization.
            $entry = EnrollmentCode::query()->withoutGlobalScopes()->where('code_hash', EnrollmentCode::hashFor((string) ($data['code'] ?? '')))->lockForUpdate()->first();
            if ($entry === null || $entry->used_at !== null) {
                Api::fail(401, 'AUTH_REQUIRED', 'This enrollment code is invalid or already used.');
            }
            if ($entry->expires_at->isPast()) {
                Api::fail(401, 'AUTH_REQUIRED', 'This enrollment code has expired. Request a new one in the portal.');
            }
            Ctx::setOrganization($entry->organization_id);

            $employee = Employee::query()->find($entry->employee_id);
            if ($employee === null || ! $employee->isActive()) {
                Api::forbidden("Inactive employees can't enroll devices.");
            }
            if (empty($data['publicKey'])) {
                Api::validation(['publicKey' => 'The agent must send its generated public key.']);
            }
            $policy = MonitoringPolicy::approved();
            if ($policy === null || ($data['acknowledgedPolicyVersion'] ?? null) !== $policy->version) {
                Api::policyBlocked('The employee must confirm the current monitoring policy version before enrollment.');
            }
            if (! Enrollment::consume($entry)) {
                Api::fail(401, 'AUTH_REQUIRED', 'This enrollment code is invalid or already used.');
            }
            [$device, $credential] = Enrollment::bind($employee, $policy, $data['publicKey'], $data['hostname'] ?? null, $data['agentVersion'] ?? null);

            return [$device, $credential, $policy->version];
        });

        return response()->json(['deviceId' => $device->id, 'deviceCredential' => $credential, 'policyVersion' => $policyVersion]);
    }

    /** Policy configuration over authenticated TLS; a changed collection scope needs a new acknowledgement. */
    public function config(): JsonResponse
    {
        $device = Ctx::get()->device;
        $policy = MonitoringPolicy::approved();

        return response()->json([
            'deviceId' => $device->id,
            'policyVersion' => $policy?->version ?? 0,
            'acknowledged' => MonitoringPolicy::hasAcknowledged($device->employee_id, $policy?->version),
            'killSwitch' => MonitoringPolicy::killSwitch(),
            'leaseMinutes' => SessionClock::leaseMinutes(),
            'offlineMinutes' => SessionClock::offlineMinutes(),
            'config' => (object) ($policy?->config ?? []),
            'exclusions' => MonitoringPolicy::exclusions($policy),
            'limits' => [
                'maxEventsPerBatch' => (int) config('portal.agent.max_events_per_batch'),
                'maxBatchBytes' => (int) config('portal.agent.max_batch_bytes'),
                'flushSeconds' => 60,
                'spoolBytes' => (int) config('portal.agent.spool_bytes'),
                'maxIntervalMs' => (int) config('portal.agent.max_interval_ms'),
                'skewSeconds' => SessionClock::skewSeconds(),
            ],
        ]);
    }

    /** Start requires a valid device, an acknowledged policy and an authorized attendance interval. */
    public function startSession(Request $request): JsonResponse
    {
        $data = Api::input($request, ['deviceCredential' => 'nullable|string', 'taskId' => 'nullable|string']);
        $ctx = Ctx::get();

        $session = DB::transaction(function () use ($ctx, $data): TrackingSession {
            $policyVersion = SessionService::assertMayStart($ctx->employee);
            $taskId = SessionService::resolveTask($data['taskId'] ?? null, $ctx->employee->id);
            $session = SessionService::start($ctx->employee, $ctx->device, $policyVersion, $taskId, false);
            $ctx->device->forceFill(['policy_version' => $policyVersion])->save();

            return $session;
        });

        return response()->json(['session' => $session->toApi(), 'leaseExpiresAt' => Api::ts($session->authorization_expires_at)]);
    }

    /**
     * Lease refresh (proposed every minute). Tells the agent whether it may keep collecting: not
     * while paused, not after the kill switch, a check-out or an expired offline allowance. The agent
     * may report employee actions taken in its own panel (`action`), its idle state and upload queue.
     */
    public function lease(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, [
            'deviceCredential' => 'nullable|string',
            'action' => 'nullable|string|in:pause,resume',
            'idle' => 'nullable|boolean',
            'pendingUploads' => 'nullable|integer|min:0|max:100000',
        ]);

        $result = DB::transaction(function () use ($id, $data): array {
            $session = $this->ownSession($id, true);
            if (! $session->isOpen()) {
                Api::invalidTransition('Session is stopped. Stop collecting.');
            }
            $now = now();

            $halt = match (true) {
                MonitoringPolicy::killSwitch() => 'KILL_SWITCH',
                Reconciler::expired($session, $now) => 'LEASE_EXPIRED',
                MonitoringPolicy::lastAttendanceKind($session->employee_id) === 'CHECK_OUT' => 'ATTENDANCE_ENDED',
                default => null,
            };
            if ($halt === 'LEASE_EXPIRED') {
                Reconciler::expire($session);
            } elseif ($halt !== null) {
                SessionService::stop($session, $halt);
                Audit::log('tracking.session.stop', 'TrackingSession', $session->id, ['reason' => $halt]);
            }
            if ($halt !== null) {
                return ['collect' => false, 'reason' => $halt, 'leaseExpiresAt' => Api::ts($session->ended_at)];
            }

            $action = $data['action'] ?? null;
            if ($action === 'pause' && $session->isCollecting()) {
                SessionService::pause($session);
                Audit::log('tracking.session.pause', 'TrackingSession', $session->id);
            } elseif ($action === 'resume' && $session->state === 'PAUSED') {
                SessionService::resume($session);
                Audit::log('tracking.session.resume', 'TrackingSession', $session->id);
            }
            if (array_key_exists('idle', $data) && $data['idle'] !== null && $session->isCollecting()) {
                $session->state = filter_var($data['idle'], FILTER_VALIDATE_BOOL) ? 'IDLE' : 'ACTIVE';
            }
            if (isset($data['pendingUploads'])) {
                $session->pending_uploads = (int) $data['pendingUploads'];
            }
            $session->authorization_expires_at = $now->copy()->addMinutes(SessionClock::leaseMinutes());
            $session->offline = false;
            SessionClock::refresh($session, $now)->save();

            return ['collect' => $session->isCollecting(), 'state' => $session->state, 'leaseExpiresAt' => Api::ts($session->authorization_expires_at)];
        });

        return response()->json($result);
    }

    /**
     * Telemetry batch. Limits: 500 events or 1 MiB (also after decompression). The response lists
     * accepted, duplicate and rejected ids and is sent only after the database commit.
     */
    public function batches(Request $request): JsonResponse
    {
        $this->boundBody($request);
        $data = Api::input($request, [
            'deviceCredential' => 'nullable|string',
            'batchId' => 'nullable|string|max:64',
            'deviceId' => 'nullable|string',
            'sessionId' => 'nullable|string',
            'schemaVersion' => 'nullable',
            'policyVersion' => 'nullable|integer',
            'sentAt' => 'nullable|date',
            'events' => 'nullable|array',
        ], ['events.array' => 'events must be an array.']);

        $events = $data['events'] ?? [];
        if (! array_is_list($events)) {
            Api::validation(['events' => 'events must be an array.']);
        }
        $max = (int) config('portal.agent.max_events_per_batch', 500);
        if (count($events) > $max) {
            Api::fail(413, 'FILE_TOO_LARGE', "A batch may contain at most $max events.");
        }
        if (($data['schemaVersion'] ?? null) !== 1) {
            Api::validation(['schemaVersion' => 'Unsupported schema version.']);
        }
        $deviceId = Ctx::get()->device->id;
        if (! empty($data['deviceId']) && $data['deviceId'] !== $deviceId) {
            Api::forbidden('The batch names a different device than the credential.');
        }

        $result = DB::transaction(function () use ($data, $deviceId): array {
            // The device row serializes its batches, so the sequence and duplicate checks are race-free.
            $device = Device::query()->lockForUpdate()->findOrFail($deviceId);
            $session = $this->ownSession((string) ($data['sessionId'] ?? ''), true);

            return Ingestion::ingest($device, $session, $data);
        });

        return response()->json($result);
    }

    /** Stop: no new collection; data collected under authority before the stop may still be uploaded. */
    public function stopSession(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, [
            'deviceCredential' => 'nullable|string',
            'reason' => 'nullable|string|in:'.implode(',', self::STOP_REASONS),
            'endedAt' => 'nullable|date',
        ]);

        $session = DB::transaction(function () use ($id, $data): TrackingSession {
            $session = $this->ownSession($id, true);
            if ($session->isOpen()) {
                $reason = $data['reason'] ?? 'EMPLOYEE_STOP';
                // An agent that stopped while offline reports when collection really ended.
                SessionService::stop($session, $reason, isset($data['endedAt']) ? Carbon::parse($data['endedAt']) : null);
                Audit::log('tracking.session.stop', 'TrackingSession', $session->id, ['reason' => $reason]);
            }

            return $session;
        });

        return response()->json(['session' => $session->toApi()]);
    }

    /**
     * Register a capture after its upload through the media broker, or a suppression marker that
     * keeps the time and reason without an image. Nothing is accepted for a time outside active
     * authority: no catch-up captures after pause, lock, stop or lease expiry.
     */
    public function screenshot(Request $request): JsonResponse
    {
        $data = Api::input($request, [
            'deviceCredential' => 'nullable|string',
            'sessionId' => 'required|string',
            'captureAt' => 'required|date',
            'mediaId' => 'nullable|string',
            'suppressionReason' => 'nullable|string|max:255',
            'monitor' => 'nullable|string|max:255',
        ]);
        $mediaId = $data['mediaId'] ?? null;
        $suppression = trim((string) ($data['suppressionReason'] ?? ''));
        if (($mediaId === null) === ($suppression === '')) {
            Api::validation(['mediaId' => 'Send either the uploaded mediaId or a suppressionReason, not both.']);
        }
        $captureAt = Carbon::parse($data['captureAt'])->utc();
        $monitor = (string) ($data['monitor'] ?? '');

        [$shot, $created] = DB::transaction(function () use ($data, $mediaId, $suppression, $captureAt, $monitor): array {
            $session = $this->ownSession($data['sessionId'], true);
            $existing = Screenshot::query()->where('session_id', $session->id)->where('capture_at', $captureAt)->where('monitor', $monitor)->first();
            if ($existing !== null) {
                return [$existing, false]; // a retried registration
            }

            $policy = MonitoringPolicy::approved();
            if (($policy?->config['screenshotsEnabled'] ?? true) === false) {
                Api::policyBlocked('Screenshots are disabled by the current monitoring policy.');
            }
            $at = $captureAt->getTimestamp();
            if (SessionClock::outsideAuthority($session, $at, $at) || $at < $session->started_at->getTimestamp() || $at > now()->getTimestamp() + SessionClock::skewSeconds()) {
                Api::policyBlocked('The capture time is outside the active authority of this session.');
            }

            if ($mediaId !== null) {
                $media = Str::isUuid($mediaId) ? MediaAsset::query()->find($mediaId) : null;
                if ($media === null || $media->category !== 'SCREENSHOT' || $media->uploader_id !== $session->employee_id
                    || ! in_array($media->state, ['SCANNING', 'TRANSFERRING', 'AVAILABLE'], true)) {
                    Api::validation(['mediaId' => 'Upload the capture through the media broker as a screenshot first.']);
                }
                if (Screenshot::query()->where('media_id', $media->id)->exists()) {
                    Api::invalidTransition('This upload is already registered as a capture.');
                }
            }

            $shot = Screenshot::query()->create([
                'session_id' => $session->id,
                'employee_id' => $session->employee_id,
                'capture_at' => $captureAt,
                'media_id' => $mediaId,
                'suppression_reason' => $mediaId === null ? $suppression : null,
                'monitor' => $monitor,
                'restricted' => false,
                'retention_until' => $captureAt->copy()->addDays(MonitoringPolicy::retentionDays('screenshotsDays', 30)),
            ]);
            if (! $session->simulated) {
                $session->increment('screenshot_count');
            }

            return [$shot, true];
        });

        return response()->json($shot->toApi(), $created ? 201 : 200);
    }

    /* ------------------------------------------------------------ helpers */

    /** A session of the calling device; any other id — including another device's session — is a 404. */
    private function ownSession(string $id, bool $lock = false): TrackingSession
    {
        $query = TrackingSession::query()->where('device_id', Ctx::get()->device->id)->when($lock, fn ($q) => $q->lockForUpdate());

        return (Str::isUuid($id) ? $query->find($id) : null) ?? Api::notFound('Session not found for this device.');
    }

    /** 413 for an oversized body; a gzip body is inflated with the same bound on its decoded size. */
    private function boundBody(Request $request): void
    {
        $max = (int) config('portal.agent.max_batch_bytes', 1024 * 1024);
        $tooLarge = static fn () => Api::fail(413, 'FILE_TOO_LARGE', "A batch may be at most $max bytes.");
        $raw = (string) $request->getContent();
        if (strlen($raw) > $max) {
            $tooLarge();
        }
        if (strtolower((string) $request->header('Content-Encoding', '')) !== 'gzip') {
            return;
        }
        $declared = strlen($raw) >= 4 ? (unpack('V', substr($raw, -4))[1] ?? 0) : 0; // ISIZE trailer
        $decoded = function_exists('gzdecode') ? @gzdecode($raw, $max) : false;
        if ($decoded === false) {
            $declared > $max ? $tooLarge() : Api::fail(400, 'VALIDATION_ERROR', 'The compressed batch could not be read.');
        }
        $json = json_decode($decoded, true);
        if (! is_array($json)) {
            Api::fail(400, 'VALIDATION_ERROR', 'The batch is not valid JSON.');
        }
        $request->json()->replace($json);
    }
}
