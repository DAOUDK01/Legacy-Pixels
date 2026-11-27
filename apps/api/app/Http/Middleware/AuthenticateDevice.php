<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\Employee;
use App\Models\Organization;
use App\Support\Api;
use App\Support\Ctx;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the Windows agent as a device principal (specification sections 3 and 10): a bound
 * device credential sent as `Authorization: Bearer <credential>`. A device can only ingest for its
 * bound employee and retrieve its configuration; it never receives portal permissions. Revoked
 * devices and inactive employees are denied even if the credential itself is still valid.
 */
class AuthenticateDevice
{
    public static function hash(string $credential): string
    {
        return hash('sha256', $credential);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $credential = (string) ($request->bearerToken() ?? $request->input('deviceCredential', ''));
        if ($credential === '') {
            Api::fail(401, 'AUTH_REQUIRED', 'Device credential required.');
        }

        $device = Device::query()->withoutGlobalScopes()->where('credential_hash', self::hash($credential))->first();
        if ($device === null) {
            Api::fail(401, 'AUTH_REQUIRED', 'Unknown device credential.');
        }
        if ($device->status !== 'ACTIVE') {
            Api::fail(401, 'AUTH_REQUIRED', 'This device has been revoked.');
        }
        $employee = Employee::query()->withoutGlobalScopes()->find($device->employee_id);
        if ($employee === null || $employee->employment_status !== 'ACTIVE') {
            Api::fail(401, 'AUTH_REQUIRED', 'The bound employee is not active.');
        }

        $ctx = Ctx::get();
        $ctx->device = $device;
        $ctx->employee = $employee;
        $ctx->roles = [];
        $ctx->permissions = [];
        Ctx::setOrganization(Organization::query()->find($device->organization_id));

        $device->forceFill(['last_seen' => now()])->saveQuietly();

        return $next($request);
    }
}
