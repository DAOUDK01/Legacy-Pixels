<?php

namespace App\Domain\Admin;

use App\Models\ActivityEvent;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\ExportJob;
use App\Models\IdempotencyKey;
use App\Models\MediaAsset;
use App\Models\PayrollRun;
use App\Models\PolicyVersion;
use App\Models\RetentionHold;
use App\Models\RetentionRun;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Retention (specification sections 11, 19, 29). Nothing is purged until the owner has approved a
 * RETENTION policy; once approved the job deletes what the policy's periods make eligible, never
 * touches records under a legal/policy hold, tombstones metadata instead of erasing history and
 * records every run. Accepted project work, HR documents, attendance and payroll are never purged here.
 */
final class Retention
{
    public const BLOCKED_REASON = 'Retention jobs and production release are blocked until the retention policy is approved by the owner.';

    public const SUPPRESSION_REASON = 'Retention expired';

    /** Record types a hold can protect. `Employee` covers everything attributed to one employee. */
    public const HOLD_TARGETS = ['Screenshot', 'ActivityEvent', 'TrackingSession', 'MediaAsset', 'ExportJob', 'Employee'];

    public const CATEGORIES = ['screenshots', 'activity_events', 'exports', 'idempotency_keys'];

    /* ------------------------------------------------------------ policy */

    public static function latestPolicy(): ?PolicyVersion
    {
        return PolicyVersion::query()->where('type', 'RETENTION')->orderByDesc('version')->first();
    }

    /** @return array{screenshotsDays:int,rawEventsDays:int,exportsHours:int} */
    public static function periods(?PolicyVersion $policy): array
    {
        $config = $policy?->config ?? [];
        $positive = static fn (mixed $v, int $default): int => is_numeric($v) && (int) $v > 0 ? (int) $v : $default;

        return [
            'screenshotsDays' => $positive($config['screenshotsDays'] ?? null, 30),
            'rawEventsDays' => $positive($config['rawEventsDays'] ?? null, 90),
            'exportsHours' => $positive($config['exportsHours'] ?? null, (int) config('portal.exports.ttl_hours', 24)),
        ];
    }

    /* ------------------------------------------------------------ holds */

    /**
     * Active holds folded into lookup sets.
     *
     * @return array{all:array<string,bool>,ids:array<string,list<string>>,employees:array<string,list<string>>,count:int}
     */
    public static function holdSet(): array
    {
        $set = ['all' => [], 'ids' => [], 'employees' => [], 'count' => 0];
        foreach (self::HOLD_TARGETS as $type) {
            $set['all'][$type] = false;
            $set['ids'][$type] = [];
            $set['employees'][$type] = [];
        }
        foreach (RetentionHold::query()->whereNull('released_at')->get() as $hold) {
            $type = $hold->target_type;
            if (! isset($set['all'][$type])) {
                continue;
            }
            $set['count']++;
            if ($type === 'Employee') {
                foreach (array_filter([$hold->target_id, $hold->employee_id]) as $employeeId) {
                    $set['employees'][$type][] = $employeeId;
                }

                continue;
            }
            if ($hold->target_id !== null && $hold->target_id !== '') {
                $set['ids'][$type][] = $hold->target_id;
            } elseif ($hold->employee_id !== null) {
                $set['employees'][$type][] = $hold->employee_id;
            } else {
                $set['all'][$type] = true;
            }
        }

        return $set;
    }

    /** @param list<string> $types */
    private static function heldEmployees(array $set, array $types): array
    {
        $ids = [];
        foreach ($types as $type) {
            array_push($ids, ...$set['employees'][$type]);
        }

        return array_values(array_unique($ids));
    }

    /** Constraint matching screenshots under a hold. */
    private static function heldScreenshots(array $set): \Closure
    {
        return static function (Builder $q) use ($set): void {
            $q->whereRaw('1 = 0');
            if ($set['all']['Screenshot'] || $set['all']['TrackingSession']) {
                $q->orWhereRaw('1 = 1');
            }
            if ($set['ids']['Screenshot']) {
                $q->orWhereIn('screenshots.id', $set['ids']['Screenshot']);
            }
            if ($set['ids']['TrackingSession']) {
                $q->orWhereIn('screenshots.session_id', $set['ids']['TrackingSession']);
            }
            if ($set['ids']['MediaAsset']) {
                $q->orWhereIn('screenshots.media_id', $set['ids']['MediaAsset']);
            }
            if ($employees = self::heldEmployees($set, ['Screenshot', 'TrackingSession', 'Employee'])) {
                $q->orWhereIn('screenshots.employee_id', $employees);
            }
        };
    }

    /** Constraint matching raw activity events under a hold. */
    private static function heldEvents(array $set): \Closure
    {
        return static function (Builder $q) use ($set): void {
            $q->whereRaw('1 = 0');
            if ($set['all']['ActivityEvent'] || $set['all']['TrackingSession']) {
                $q->orWhereRaw('1 = 1');
            }
            if ($set['ids']['ActivityEvent']) {
                $q->orWhereIn('activity_events.id', $set['ids']['ActivityEvent']);
            }
            if ($set['ids']['TrackingSession']) {
                $q->orWhereIn('activity_events.session_id', $set['ids']['TrackingSession']);
            }
            if ($employees = self::heldEmployees($set, ['ActivityEvent', 'TrackingSession', 'Employee'])) {
                $q->orWhereIn('activity_events.session_id', TrackingSession::query()->select('id')->whereIn('employee_id', $employees));
            }
        };
    }

    /** Constraint matching export jobs under a hold. */
    private static function heldExports(array $set): \Closure
    {
        return static function (Builder $q) use ($set): void {
            $q->whereRaw('1 = 0');
            if ($set['all']['ExportJob']) {
                $q->orWhereRaw('1 = 1');
            }
            if ($set['ids']['ExportJob']) {
                $q->orWhereIn('export_jobs.id', $set['ids']['ExportJob']);
            }
            if ($employees = self::heldEmployees($set, ['ExportJob', 'Employee'])) {
                $q->orWhereIn('export_jobs.requested_by', Employee::query()->select('user_id')->whereIn('id', $employees)->whereNotNull('user_id'));
            }
        };
    }

    /* ------------------------------------------------------------ candidates */

    /** Screenshots past retention that still reference an image. */
    private static function screenshotCandidates(int $days): Builder
    {
        return Screenshot::query()->whereNotNull('media_id')->where('capture_at', '<', now()->subDays($days));
    }

    private static function eventCandidates(int $days): Builder
    {
        return ActivityEvent::query()->where('start_at', '<', now()->subDays($days));
    }

    /** Expired temporary exports; with policy hours, also anything older than the approved period. */
    private static function exportCandidates(?int $hours): Builder
    {
        return ExportJob::query()->where(function (Builder $q) use ($hours): void {
            $q->where('expires_at', '<', now());
            if ($hours !== null) {
                $q->orWhere('created_at', '<', now()->subHours($hours));
            }
        });
    }

    /** @return array{eligible:int,held:int} */
    private static function counts(Builder $candidates, \Closure $held): array
    {
        return [
            'eligible' => (clone $candidates)->whereNot($held)->count(),
            'held' => (clone $candidates)->where($held)->count(),
        ];
    }

    /* ------------------------------------------------------------ summary (GET /admin/retention) */

    /** Same JSON keys as the portal's RetentionDto, plus active hold and recent run information. */
    public static function summary(): array
    {
        $latest = self::latestPolicy();
        $approved = PolicyVersion::approved('RETENTION');
        $periods = self::periods($approved ?? $latest);
        $set = self::holdSet();

        $shots = self::counts(self::screenshotCandidates($periods['screenshotsDays']), self::heldScreenshots($set));
        $events = self::counts(self::eventCandidates($periods['rawEventsDays']), self::heldEvents($set));
        $exports = self::counts(self::exportCandidates($periods['exportsHours']), self::heldExports($set));
        $lastRun = RetentionRun::query()->where('status', '!=', 'BLOCKED')->max('ran_at');

        return array_filter([
            'policyApproved' => $approved !== null,
            'policyStatus' => $latest?->status ?? 'MISSING',
            'rules' => [
                ['category' => 'Screenshots', 'period' => $periods['screenshotsDays'].' days', 'eligible' => $shots['eligible'], 'held' => $shots['held']],
                ['category' => 'Raw app/domain/idle events', 'period' => $periods['rawEventsDays'].' days', 'eligible' => $events['eligible'], 'held' => $events['held']],
                ['category' => 'Temporary exports', 'period' => $periods['exportsHours'].' hours', 'eligible' => $exports['eligible'], 'held' => $exports['held']],
                ['category' => 'HR documents', 'period' => 'Pending approved schedule', 'eligible' => 0, 'held' => EmployeeDocument::query()->count()],
                ['category' => 'Approved attendance & payroll', 'period' => 'Per approved records schedule', 'eligible' => 0, 'held' => PayrollRun::query()->count()],
            ],
            'lastRunAt' => $approved !== null && $lastRun !== null ? Api::ts(Carbon::parse($lastRun, 'UTC')) : null,
            'blockedReason' => $approved === null ? self::BLOCKED_REASON : null,
            'activeHolds' => $set['count'],
            'lastRuns' => RetentionRun::query()->orderByDesc('ran_at')->orderByDesc('id')->limit(8)->get()->map(static fn (RetentionRun $r) => $r->toApi())->all(),
        ], static fn ($v) => $v !== null);
    }

    /* ------------------------------------------------------------ run (retention:run) */

    /**
     * Run retention for the organization in context.
     *
     * @return array{status:string,policyVersion:?int,categories:list<array{category:string,eligible:int,deleted:int,held:int,failed:int}>}
     */
    public static function run(bool $dryRun = false): array
    {
        $policy = PolicyVersion::approved('RETENTION');
        if ($policy === null) {
            if (! $dryRun) {
                DB::transaction(function (): void {
                    $run = RetentionRun::query()->create([
                        'category' => 'all', 'status' => 'BLOCKED', 'detail' => 'No approved RETENTION policy.', 'ran_at' => now(),
                    ]);
                    Audit::log('retention.run', 'RetentionRun', $run->id, ['result' => 'DENIED', 'reason' => self::BLOCKED_REASON]);
                });
            }

            return ['status' => 'BLOCKED', 'policyVersion' => null, 'categories' => []];
        }

        $periods = self::periods($policy);
        $set = self::holdSet();
        $results = [
            self::runScreenshots($periods['screenshotsDays'], $set, $dryRun),
            self::runEvents($periods['rawEventsDays'], $set, $dryRun),
            self::runExports($periods['exportsHours'], $set, $dryRun),
            self::runIdempotencyKeys($dryRun),
        ];

        $failed = array_sum(array_column($results, 'failed'));
        if (! $dryRun) {
            DB::transaction(function () use ($results, $policy, $failed): void {
                $ranAt = now();
                foreach ($results as $result) {
                    $run = RetentionRun::query()->create($result + [
                        'status' => $result['failed'] > 0 ? 'FAILED' : 'COMPLETED',
                        'detail' => 'Retention policy v'.$policy->version,
                        'ran_at' => $ranAt,
                    ]);
                    Audit::log('retention.run', 'RetentionRun', $run->id, [
                        'result' => $result['failed'] > 0 ? 'FAILED' : 'SUCCESS',
                        'after' => $result + ['policyVersion' => $policy->version],
                    ]);
                }
                if ($failed > 0) {
                    // Failed deletions alert and are retried by the next run (section 29).
                    Notifier::role('ADMIN', 'SYNC_FAILURE', 'Retention deletions failed', "$failed item(s) could not be deleted and will be retried by the next retention run.", '/admin?tab=retention', true);
                }
            });
        }

        return ['status' => $failed > 0 ? 'FAILED' : 'COMPLETED', 'policyVersion' => (int) $policy->version, 'categories' => $results];
    }

    private static function runScreenshots(int $days, array $set, bool $dryRun): array
    {
        $held = self::heldScreenshots($set);
        $counts = self::counts(self::screenshotCandidates($days), $held);
        $result = ['category' => 'screenshots', 'eligible' => $counts['eligible'], 'deleted' => 0, 'held' => $counts['held'], 'failed' => 0];
        if ($dryRun || $counts['eligible'] === 0) {
            return $result;
        }

        self::screenshotCandidates($days)->whereNot($held)->chunkById(200, function ($shots) use (&$result): void {
            foreach ($shots as $shot) {
                try {
                    $media = MediaAsset::query()->find($shot->media_id);
                    if ($media !== null && $media->state !== 'DELETED') {
                        self::deleteBytes($media);
                    }
                    DB::transaction(function () use ($shot, $media): void {
                        // Tombstone the metadata; the screenshot row stays as a suppression marker that keeps
                        // the capture time and reason without the image (section 11).
                        $media?->forceFill(['state' => 'DELETED', 'deleted_at' => now()])->save();
                        $shot->forceFill(['media_id' => null, 'suppression_reason' => self::SUPPRESSION_REASON])->save();
                    });
                    $result['deleted']++;
                } catch (Throwable $e) {
                    $result['failed']++;
                    Log::warning('retention.screenshot_failed', ['screenshot' => $shot->id, 'error' => $e->getMessage()]);
                }
            }
        });

        return $result;
    }

    /** Remove the stored bytes through the storage layer when the media domain provides one. */
    private static function deleteBytes(MediaAsset $media): void
    {
        $contract = 'App\\Domain\\Media\\StorageBroker';
        if (! interface_exists($contract) && ! class_exists($contract)) {
            return; // no storage layer in this build: metadata is tombstoned only
        }
        // The media domain resolves the broker that wrote the asset (a container binding overrides it).
        $resolver = 'App\\Domain\\Media\\Storage\\StorageBrokers';
        $broker = class_exists($resolver) ? $resolver::for($media) : (app()->bound($contract) ? app($contract) : null);
        // Removing an object that is already gone succeeds; any other failure leaves the asset for the next run.
        $broker?->delete($media);
    }

    private static function runEvents(int $days, array $set, bool $dryRun): array
    {
        $held = self::heldEvents($set);
        $counts = self::counts(self::eventCandidates($days), $held);
        $result = ['category' => 'activity_events', 'eligible' => $counts['eligible'], 'deleted' => 0, 'held' => $counts['held'], 'failed' => 0];
        if ($dryRun || $counts['eligible'] === 0) {
            return $result;
        }
        try {
            while (true) {
                $ids = self::eventCandidates($days)->whereNot($held)->limit(500)->pluck('id');
                if ($ids->isEmpty()) {
                    break;
                }
                $result['deleted'] += ActivityEvent::query()->whereIn('id', $ids)->delete();
            }
        } catch (Throwable $e) {
            $result['failed'] = max(0, $result['eligible'] - $result['deleted']);
            Log::warning('retention.activity_events_failed', ['error' => $e->getMessage()]);
        }

        return $result;
    }

    private static function runExports(?int $hours, array $set, bool $dryRun): array
    {
        $held = self::heldExports($set);
        $counts = self::counts(self::exportCandidates($hours), $held);
        $result = ['category' => 'exports', 'eligible' => $counts['eligible'], 'deleted' => 0, 'held' => $counts['held'], 'failed' => 0];
        if ($dryRun || $counts['eligible'] === 0) {
            return $result;
        }
        try {
            $result['deleted'] = self::exportCandidates($hours)->whereNot($held)->delete();
        } catch (Throwable $e) {
            $result['failed'] = $result['eligible'];
            Log::warning('retention.exports_failed', ['error' => $e->getMessage()]);
        }

        return $result;
    }

    private static function runIdempotencyKeys(bool $dryRun): array
    {
        $query = IdempotencyKey::query()->where('expires_at', '<', now());
        $result = ['category' => 'idempotency_keys', 'eligible' => (clone $query)->count(), 'deleted' => 0, 'held' => 0, 'failed' => 0];
        if (! $dryRun && $result['eligible'] > 0) {
            try {
                $result['deleted'] = $query->delete();
            } catch (Throwable $e) {
                $result['failed'] = $result['eligible'];
                Log::warning('retention.idempotency_keys_failed', ['error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /**
     * Remove export jobs whose download window has passed (exports:prune). Holds are still honoured.
     *
     * @return array{deleted:int,held:int}
     */
    public static function pruneExpiredExports(bool $dryRun = false): array
    {
        $result = self::runExports(null, self::holdSet(), $dryRun);

        return ['deleted' => $dryRun ? $result['eligible'] : $result['deleted'], 'held' => $result['held']];
    }
}
