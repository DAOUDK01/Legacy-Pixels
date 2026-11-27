<?php

namespace App\Domain\Monitoring;

use App\Http\Middleware\AuthenticateDevice;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EnrollmentCode;
use App\Models\PolicyVersion;
use App\Support\Audit;
use App\Support\Notifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Device enrollment (specification section 10): an authenticated employee requests a short-lived,
 * single-use code; the agent exchanges it — together with its generated public key and the policy
 * version the employee confirmed — for a device credential that is returned exactly once.
 *
 * Only SHA-256 hashes of the code and of the credential are stored in the database. So the portal
 * can keep showing the pending code to its owner until it expires, an encrypted copy is held in the
 * cache for the code's lifetime and removed as soon as the code is used or superseded.
 */
final class Enrollment
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I look-alikes

    /** @return array{code:string,expiresAt:\Illuminate\Support\Carbon} */
    public static function issue(Employee $employee): array
    {
        $now = now();
        foreach (EnrollmentCode::query()->where('employee_id', $employee->id)->whereNull('used_at')->get() as $older) {
            $older->forceFill(['used_at' => $now])->save(); // a new code supersedes older ones
            Cache::forget(self::cacheKey($older->id));
        }

        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $code = EnrollmentCode::normalize($raw);
        $expiresAt = $now->copy()->addMinutes(max(1, (int) config('portal.agent.enrollment_minutes', 10)));
        $entry = EnrollmentCode::query()->create(['employee_id' => $employee->id, 'code_hash' => EnrollmentCode::hashFor($code), 'expires_at' => $expiresAt]);
        Cache::put(self::cacheKey($entry->id), Crypt::encryptString($code), $expiresAt);
        Audit::log('agent.enroll_code.issue', 'Employee', $employee->id);

        return ['code' => $code, 'expiresAt' => $expiresAt];
    }

    /** The employee's pending code, while it is still valid and displayable. */
    public static function pending(string $employeeId): ?array
    {
        $entry = EnrollmentCode::query()->where('employee_id', $employeeId)->whereNull('used_at')->where('expires_at', '>', now())
            ->orderByDesc('created_at')->first();
        if ($entry === null) {
            return null;
        }
        try {
            $cipher = Cache::get(self::cacheKey($entry->id));
            $code = is_string($cipher) ? Crypt::decryptString($cipher) : null;
        } catch (Throwable) {
            $code = null;
        }

        return $code === null ? null : ['code' => $code, 'expiresAt' => $entry->expires_at];
    }

    /** Atomically consume a code: of two concurrent exchanges only one succeeds. */
    public static function consume(EnrollmentCode $entry): bool
    {
        $claimed = EnrollmentCode::query()->whereKey($entry->id)->whereNull('used_at')->update(['used_at' => now()]);
        Cache::forget(self::cacheKey($entry->id));

        return $claimed === 1;
    }

    /**
     * Bind a new device to the employee and issue its credential.
     *
     * @return array{0:Device,1:string} the device and the credential (shown once, stored hashed)
     */
    public static function bind(Employee $employee, PolicyVersion $policy, string $publicKey, ?string $hostname, ?string $agentVersion): array
    {
        $now = now();
        $credential = 'dvc_'.bin2hex(random_bytes(24));
        $device = Device::query()->create([
            'employee_id' => $employee->id,
            'hostname' => mb_substr($hostname !== null && $hostname !== '' ? $hostname : 'WINDOWS-PC', 0, 63),
            'agent_version' => $agentVersion !== null && $agentVersion !== '' ? $agentVersion : (string) config('portal.agent.latest_version', '1.0.3'),
            'status' => 'ACTIVE',
            'public_key' => $publicKey,
            'credential_hash' => AuthenticateDevice::hash($credential),
            'enrolled_at' => $now,
            'last_seen' => $now,
            'policy_version' => $policy->version,
            'next_seq' => 1,
        ]);
        // Confirming the policy version in the agent is the employee's acknowledgement of it.
        MonitoringPolicy::acknowledge($employee->id, $policy);

        Audit::log('agent.enroll', 'Device', $device->id, ['actorType' => 'DEVICE', 'actorId' => $device->id, 'actorLabel' => $device->hostname]);
        Notifier::employee($employee->id, 'SECURITY', 'Device enrolled',
            "{$device->hostname} was bound to your account for authorized tracking. If this wasn't you, ask an administrator to revoke it.", '/tracking', true);

        return [$device, $credential];
    }

    private static function cacheKey(string $id): string
    {
        return "monitoring:enrollment-code:$id";
    }
}
