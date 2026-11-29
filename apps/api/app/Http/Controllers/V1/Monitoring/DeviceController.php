<?php

namespace App\Http\Controllers\V1\Monitoring;

use App\Domain\Monitoring\Enrollment;
use App\Domain\Monitoring\MonitoringPolicy;
use App\Domain\Monitoring\SessionService;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Employee;
use App\Models\TrackingSession;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Enrolled devices, enrollment codes and the privacy notice (specification sections 10, 11, 25). */
class DeviceController extends Controller
{
    /** Administrators see every device; everyone else only the devices bound to them. */
    public function index(): JsonResponse
    {
        $all = Authz::can('device.read');
        $employeeId = Ctx::employeeId();
        if (! $all && $employeeId === null) {
            return response()->json([]);
        }
        $devices = Device::query()->when(! $all, fn ($q) => $q->where('employee_id', $employeeId))->orderBy('created_at')->orderBy('id')->get();
        $names = Employee::withTrashed()->whereIn('id', $devices->pluck('employee_id')->unique())->pluck('display_name', 'id');

        return response()->json($devices->map(fn (Device $d) => $d->toApi() + ['employeeName' => $names[$d->employee_id] ?? 'Unknown'])->values());
    }

    /**
     * Revocation is immediate on the server: the credential stops authenticating, open sessions on
     * the device are stopped, and an offline agent stops at the end of its offline allowance.
     */
    public function revoke(Request $request, string $id): JsonResponse
    {
        Authz::require('device.revoke');
        $data = Api::input($request, ['reason' => 'nullable|string|max:255']);

        $device = DB::transaction(function () use ($id, $data): Device {
            $device = (Str::isUuid($id) ? Device::query()->lockForUpdate()->find($id) : null) ?? Api::notFound('Device not found.');
            if ($device->status === 'REVOKED') {
                Api::invalidTransition('Device is already revoked.');
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            if (mb_strlen($reason) < 3) {
                Api::validation(['reason' => 'A reason is required.']);
            }

            $before = $device->status;
            $device->forceFill(['status' => 'REVOKED', 'revoked_at' => now(), 'revoked_reason' => $reason])->save();
            foreach (TrackingSession::query()->where('device_id', $device->id)->whereNull('ended_at')->lockForUpdate()->get() as $session) {
                SessionService::stop($session, 'DEVICE_REVOKED');
                Audit::log('tracking.session.stop', 'TrackingSession', $session->id, ['reason' => 'Device revoked']);
            }

            Audit::log('device.revoke', 'Device', $device->id, ['reason' => $reason, 'before' => ['status' => $before], 'after' => ['status' => 'REVOKED']]);
            $owner = Employee::withTrashed()->whereKey($device->employee_id)->value('display_name') ?? 'Unknown';
            Notifier::role('ADMIN', 'SECURITY', 'Device revoked', "{$device->hostname} ($owner) was revoked: $reason", '/admin?tab=devices', true);
            Notifier::employee($device->employee_id, 'SECURITY', 'Device revoked', "{$device->hostname} can no longer track or upload. Any running session on it was stopped.", '/tracking', true);

            return $device;
        });

        return response()->json($device->toApi());
    }

    /** Short-lived single-use code the employee types into the agent (proposed 10 minutes). */
    public function enrollCode(Request $request): JsonResponse
    {
        Api::input($request, []);
        $employee = Ctx::employee() ?? Api::forbidden('Only employees can enroll a device.');
        if (! $employee->isActive()) {
            Api::forbidden("Inactive employees can't enroll devices.");
        }

        $code = DB::transaction(fn () => Enrollment::issue($employee));

        return response()->json(['code' => $code['code'], 'expiresAt' => Api::ts($code['expiresAt'])]);
    }

    /** Privacy notice data for every signed-in user (specification section 25). */
    public function privacyNotice(): JsonResponse
    {
        $employeeId = Ctx::employeeId();
        $approved = MonitoringPolicy::approved();
        $ack = $employeeId !== null ? MonitoringPolicy::latestAcknowledgement($employeeId) : null;

        return response()->json(Api::compact([
            'monitoring' => $approved?->toApi(),
            'pendingMonitoring' => MonitoringPolicy::pending()?->toApi(),
            'retention' => MonitoringPolicy::retention()?->toApi(),
            'acknowledged' => $approved !== null && $ack !== null && $ack->version >= $approved->version,
            'acknowledgedAt' => Api::ts($ack?->acknowledged_at),
            'isEmployee' => $employeeId !== null,
            'organization' => Ctx::org()?->name,
        ]));
    }
}
