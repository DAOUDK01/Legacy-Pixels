<?php

namespace App\Domain\Admin;

use App\Models\Device;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\PolicyVersion;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * Versioned policies (specification sections 15, 28): requirements affecting privacy, pay, scoring
 * weights or authority are drafted as a new version per type, previewed for impact, submitted and
 * approved by the owner only. Approval supersedes the previously approved version of that type in the
 * same transaction; earlier versions are never edited, so historical records keep their original version.
 */
final class Policies
{
    public const TYPES = ['MONITORING', 'ATTENDANCE', 'LEAVE', 'OVERTIME', 'COMPENSATION', 'RETENTION', 'SCORING'];

    /** API shape of a policy version with its impact preview. */
    public static function dto(PolicyVersion $policy, ?array $employeeNames = null): array
    {
        $row = $policy->toApi();
        $row['config'] = ($policy->config ?? []) === [] ? new \stdClass : $policy->config;
        $row['impact'] = self::impact($policy);
        if ($employeeNames !== null && $policy->approved_by !== null) {
            $row['approverName'] = $employeeNames[$policy->approved_by] ?? 'Unknown';
        }

        return $row;
    }

    /** Integral floats compare equal to integers, as they do for the portal (15.0 === 15). */
    private static function normalize(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (int) $value;
        }
        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        return $value;
    }

    private static function show(mixed $value): string
    {
        return $value === null ? 'unset' : Csv::text($value);
    }

    /** Human-readable impact preview shown before submission and approval of sensitive changes. */
    public static function impact(PolicyVersion $policy): string
    {
        $current = PolicyVersion::approved($policy->type);
        $config = $policy->config ?? [];
        $currentConfig = $current?->config ?? [];

        $changes = [];
        foreach ($config as $key => $value) {
            if (json_encode(self::normalize($value)) !== json_encode(self::normalize($currentConfig[$key] ?? null))) {
                $changes[] = $key.' '.self::show($currentConfig[$key] ?? null).' → '.self::show($value);
            }
        }

        $parts = [$changes !== []
            ? 'Changes vs v'.($current?->version ?? '—').': '.implode(', ', $changes).'.'
            : 'No configuration changes vs the approved version.'];

        switch ($policy->type) {
            case 'MONITORING':
                $enrolled = Device::query()->where('status', 'ACTIVE')->count();
                $parts[] = "Collection scope change: all $enrolled enrolled employees must acknowledge v{$policy->version} before new sessions start.";
                break;
            case 'COMPENSATION':
                $parts[] = 'Applies to payroll periods starting on or after the effective date; locked runs are not changed.';
                break;
            case 'RETENTION':
                $parts[] = 'Approval enables retention jobs and removes a production release blocker.';
                break;
            case 'ATTENDANCE':
            case 'LEAVE':
                $active = Employee::query()->where('employment_status', 'ACTIVE')->count();
                $parts[] = "Affects $active active employees from the effective date; history keeps its original policy version.";
                break;
        }

        return implode(' ', $parts);
    }

    /** Field errors for a policy configuration: a flat object of string, number or boolean settings. */
    public static function configErrors(mixed $config): array
    {
        if ($config === null) {
            return [];
        }
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            return ['config' => 'Configuration must be an object of settings.'];
        }
        if (count($config) > 60) {
            return ['config' => 'Too many configuration settings.'];
        }
        foreach ($config as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $key)) {
                return ['config' => 'Setting names must be simple identifiers.'];
            }
            if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
                return ['config' => "Setting \"$key\" must be text, a number or true/false."];
            }
            if (is_string($value) && mb_strlen($value) > 500) {
                return ['config' => "Setting \"$key\" is too long."];
            }
        }

        return [];
    }

    /** @param array{type:string,title:string,summary:string,config:?array,effectiveFrom:string} $data */
    public static function draft(array $data): PolicyVersion
    {
        return DB::transaction(function () use ($data): PolicyVersion {
            // Deleted drafts keep their version number (unique per type), so numbering counts them too.
            $latest = PolicyVersion::withTrashed()->where('type', $data['type'])->orderByDesc('version')->lockForUpdate()->first();
            $policy = PolicyVersion::query()->create([
                'type' => $data['type'],
                'version' => ($latest?->version ?? 0) + 1,
                'title' => $data['title'],
                'summary' => $data['summary'],
                'config' => $data['config'] ?? ($latest?->trashed() ? PolicyVersion::query()->where('type', $data['type'])->orderByDesc('version')->first() : $latest)?->config ?? [],
                'effective_from' => $data['effectiveFrom'],
                'status' => 'DRAFT',
                'created_by' => Ctx::employeeId(),
            ]);
            Audit::log('policy.draft', 'PolicyVersion', $policy->id, [
                'after' => ['type' => $policy->type, 'version' => $policy->version, 'effectiveFrom' => $data['effectiveFrom'], 'config' => $policy->config],
            ]);

            return $policy;
        });
    }

    /** @param array{title?:string,summary?:string,config?:array,effectiveFrom?:string} $changes */
    public static function update(string $id, array $changes): PolicyVersion
    {
        return DB::transaction(function () use ($id, $changes): PolicyVersion {
            $policy = self::locked($id);
            if ($policy->status !== 'DRAFT') {
                Api::invalidTransition('Only draft policy versions can be edited. Approved policies change through a new version.');
            }
            $snapshot = static fn (PolicyVersion $p): array => [
                'title' => $p->title, 'summary' => $p->summary, 'config' => $p->config ?? [],
                'effectiveFrom' => $p->effective_from?->toDateString(),
            ];
            $before = $snapshot($policy);
            $policy->forceFill(array_filter([
                'title' => $changes['title'] ?? null,
                'summary' => $changes['summary'] ?? null,
                'config' => $changes['config'] ?? null,
                'effective_from' => $changes['effectiveFrom'] ?? null,
            ], static fn ($v) => $v !== null))->save();
            Audit::log('policy.update', 'PolicyVersion', $policy->id, ['before' => $before, 'after' => $snapshot($policy)]);

            return $policy;
        });
    }

    /** Soft-delete a draft or pending version; approved/superseded versions are history. */
    public static function delete(string $id, ?string $reason): void
    {
        DB::transaction(function () use ($id, $reason): void {
            $policy = self::locked($id);
            if (! in_array($policy->status, ['DRAFT', 'PENDING_APPROVAL'], true)) {
                Api::invalidTransition('Approved policies cannot be deleted; they are superseded by approving a new version instead.');
            }
            $policy->delete();
            Audit::log('policy.delete', 'PolicyVersion', $policy->id, [
                'reason' => $reason,
                'before' => ['type' => $policy->type, 'version' => $policy->version, 'status' => $policy->status],
                'after' => ['deleted' => true],
            ]);
        });
    }

    public static function submit(string $id): PolicyVersion
    {
        return DB::transaction(function () use ($id): PolicyVersion {
            $policy = self::locked($id);
            if ($policy->status !== 'DRAFT') {
                Api::invalidTransition('Only drafts can be submitted for approval.');
            }
            $policy->forceFill(['status' => 'PENDING_APPROVAL'])->save();
            Audit::log('policy.submit', 'PolicyVersion', $policy->id, ['before' => ['status' => 'DRAFT'], 'after' => ['status' => 'PENDING_APPROVAL']]);
            Notifier::role('OWNER', 'POLICY_ACK', 'Policy awaiting approval', "{$policy->title} needs owner approval.", '/admin?tab=policies', true);

            return $policy;
        });
    }

    /** Owner approval with a recorded rationale; supersedes the approved version of the same type. */
    public static function approve(string $id, string $reason, ?string $effectiveFrom = null): PolicyVersion
    {
        return DB::transaction(function () use ($id, $reason, $effectiveFrom): PolicyVersion {
            $policy = self::locked($id);
            if (! in_array($policy->status, ['PENDING_APPROVAL', 'DRAFT'], true)) {
                Api::invalidTransition("This policy version can't be approved.");
            }
            $before = ['status' => $policy->status, 'effectiveFrom' => $policy->effective_from?->toDateString()];

            $superseded = PolicyVersion::query()->where('type', $policy->type)->where('status', 'APPROVED')->lockForUpdate()->get();
            foreach ($superseded as $previous) {
                $previous->forceFill(['status' => 'SUPERSEDED'])->save();
            }

            $policy->forceFill(array_filter([
                'status' => 'APPROVED',
                'approved_by' => Ctx::employeeId(),
                'approved_at' => now(),
                'approval_rationale' => $reason,
                'effective_from' => $effectiveFrom,
            ], static fn ($v) => $v !== null))->save();

            if ($policy->type === 'MONITORING') {
                // The agent, the tracking API and reports read the active monitoring policy from the organization.
                $org = Organization::query()->whereKey(Ctx::orgId())->lockForUpdate()->first();
                $org->forceFill(['active_policy_version' => $policy->version])->save();
                Ctx::get()->org = $org;
                // A changed collection scope requires a new acknowledgement from every active employee (section 12).
                foreach (Employee::query()->where('employment_status', 'ACTIVE')->orderBy('employee_code')->pluck('id') as $employeeId) {
                    Notifier::employee($employeeId, 'POLICY_ACK', "Acknowledge monitoring policy v{$policy->version}",
                        'The collection scope changed. New tracking sessions require your acknowledgement.', '/tracking', true);
                }
            }

            Audit::log('policy.approve', 'PolicyVersion', $policy->id, [
                'reason' => $reason,
                'before' => $before,
                'after' => [
                    'status' => 'APPROVED', 'type' => $policy->type, 'version' => $policy->version,
                    'effectiveFrom' => $policy->effective_from?->toDateString(),
                    'supersededVersions' => $superseded->pluck('version')->all(),
                ],
            ]);

            return $policy;
        });
    }

    private static function locked(string $id): PolicyVersion
    {
        return (Lookup::uuid($id) ? PolicyVersion::query()->lockForUpdate()->find($id) : null) ?? Api::notFound('Policy not found.');
    }
}
