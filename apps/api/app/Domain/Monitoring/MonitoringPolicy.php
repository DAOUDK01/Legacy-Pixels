<?php

namespace App\Domain\Monitoring;

use App\Models\AttendanceEvent;
use App\Models\PolicyAcknowledgement;
use App\Models\PolicyVersion;
use App\Support\Ctx;

/**
 * Preconditions for authorized tracking (specification section 10): the approved MONITORING policy,
 * the employee's acknowledgement of it, an authorized attendance interval and the organization-wide
 * kill switch.
 */
final class MonitoringPolicy
{
    public const TYPE = 'MONITORING';

    /** Applications and domains that always suppress capture, in addition to policy-configured ones. */
    private const EXCLUDED_APPS = ['1Password.exe', 'KeePass.exe', 'Bitwarden.exe'];

    private const EXCLUDED_DOMAINS = ['accounts.google.com', 'bank.example'];

    public static function approved(): ?PolicyVersion
    {
        return PolicyVersion::approved(self::TYPE);
    }

    public static function pending(): ?PolicyVersion
    {
        return PolicyVersion::query()->where('type', self::TYPE)->where('status', 'PENDING_APPROVAL')->orderByDesc('version')->first();
    }

    /** Latest retention policy (it may still be a draft: production release blocks until approved). */
    public static function retention(): ?PolicyVersion
    {
        return PolicyVersion::query()->where('type', 'RETENTION')->orderByDesc('version')->first();
    }

    public static function latestAcknowledgement(string $employeeId): ?PolicyAcknowledgement
    {
        return PolicyAcknowledgement::query()->where('employee_id', $employeeId)->where('policy_type', self::TYPE)->orderByDesc('version')->first();
    }

    /** True when the employee acknowledged the given (current) policy version. */
    public static function hasAcknowledged(string $employeeId, ?int $version): bool
    {
        if ($version === null) {
            return false;
        }
        $latest = self::latestAcknowledgement($employeeId);

        return $latest !== null && $latest->version >= $version;
    }

    /** Record the acknowledgement once per (employee, version); repeating it changes nothing. */
    public static function acknowledge(string $employeeId, PolicyVersion $policy): PolicyAcknowledgement
    {
        return PolicyAcknowledgement::query()->firstOrCreate(
            ['employee_id' => $employeeId, 'policy_type' => self::TYPE, 'version' => $policy->version],
            ['acknowledged_at' => now(), 'notice_hash' => self::noticeHash($policy)],
        );
    }

    /** Hash of the notice the employee was shown (specification section 22, Acknowledgement). */
    public static function noticeHash(PolicyVersion $policy): string
    {
        return hash('sha256', json_encode([$policy->type, $policy->version, $policy->title, $policy->summary, $policy->config]));
    }

    /** Kind of the employee's most recent attendance event in the last 20 hours, if any. */
    public static function lastAttendanceKind(string $employeeId): ?string
    {
        return AttendanceEvent::query()->where('employee_id', $employeeId)->where('occurred_at', '>=', now()->subHours(20))
            ->orderByDesc('occurred_at')->orderByDesc('created_at')->value('kind');
    }

    /** Tracking only runs inside an authorized attendance interval: a current check-in, not on a break. */
    public static function isCheckedIn(string $employeeId): bool
    {
        return in_array(self::lastAttendanceKind($employeeId), ['CHECK_IN', 'BREAK_END'], true);
    }

    /** Server kill switch: disables new sessions and stops collection at the next lease refresh. */
    public static function killSwitch(): bool
    {
        return (bool) Ctx::org()?->setting('agentKillSwitch', false);
    }

    public static function screenshotCadenceMinutes(): int
    {
        $memo = &Ctx::get()->memo;

        return $memo['monitoring.cadence'] ??= max(1, (int) (self::approved()?->config['screenshotCadenceMinutes'] ?? 10));
    }

    /** @return array{apps:list<string>,domains:list<string>} */
    public static function exclusions(?PolicyVersion $policy): array
    {
        $extra = static function (mixed $value): array {
            $items = is_array($value) ? $value : explode(',', (string) $value);

            return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $items), static fn ($v) => $v !== ''));
        };
        $config = $policy?->config ?? [];

        return [
            'apps' => array_values(array_unique([...self::EXCLUDED_APPS, ...$extra($config['excludedApps'] ?? [])])),
            'domains' => array_values(array_unique([...self::EXCLUDED_DOMAINS, ...$extra($config['excludedDomains'] ?? [])])),
        ];
    }

    public static function retentionDays(string $key, int $default): int
    {
        return max(1, (int) (self::retention()?->config[$key] ?? $default));
    }
}
