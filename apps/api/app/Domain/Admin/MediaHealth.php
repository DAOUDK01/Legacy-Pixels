<?php

namespace App\Domain\Admin;

use App\Models\BackupManifest;
use App\Models\MediaAsset;
use App\Support\Api;
use App\Support\Ctx;
use App\Support\Outbox;

/**
 * Storage and pipeline health for operators (specification sections 17, 19, 29): pooled capacity with
 * the 70% / 85% / 95% alert levels, pending transfers, failed scans, quarantine, outbox backlog and
 * backup freshness. Everything is derived from the database; no Drive credential or file id is exposed.
 */
final class MediaHealth
{
    public const THRESHOLDS = [70, 85, 95];

    /** States whose bytes no longer (or never did) occupy the pool. */
    public const NOT_STORED = ['DELETED', 'EXPIRED'];

    /** Section 19 sizing example: 50 employees x 8 h x 6 captures/h x 22 days x 0.2 MB. */
    public const SCREENSHOT_FORECAST_BYTES = 10_560_000_000;

    public static function level(float $pct): string
    {
        return match (true) {
            $pct >= 95 => 'CRITICAL_95',
            $pct >= 85 => 'HIGH_85',
            $pct >= 70 => 'WARN_70',
            default => 'OK',
        };
    }

    /** @return array<string,array{bytes:int,files:int}> keyed by media category */
    public static function usageByCategory(): array
    {
        $usage = [];
        $rows = MediaAsset::query()
            ->whereNotIn('state', self::NOT_STORED)
            ->selectRaw('category, COUNT(*) AS files, SUM(COALESCE(actual_size, size_bytes)) AS bytes')
            ->groupBy('category')
            ->toBase()->get();
        foreach ($rows as $row) {
            $usage[(string) $row->category] = ['bytes' => (int) $row->bytes, 'files' => (int) $row->files];
        }

        return $usage;
    }

    /** Most recent recorded backup for this organization (or a platform-wide one). */
    public static function lastBackupAt(?string $kind = null): ?\Illuminate\Support\Carbon
    {
        $orgId = Ctx::orgId();
        $taken = BackupManifest::query()
            ->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $orgId))
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->max('taken_at');

        return $taken === null ? null : \Illuminate\Support\Carbon::parse($taken, 'UTC');
    }

    /** Same JSON keys as the portal's MediaHealthDto. */
    public static function dto(): array
    {
        $org = Ctx::org();
        $pool = max(1, (int) config('portal.storage.pool_bytes'));
        $usage = self::usageByCategory();

        $byCategory = [];
        foreach ($usage as $category => $row) {
            $byCategory[] = ['category' => $category, 'bytes' => $row['bytes']];
        }
        // Other consumption of the shared Workspace pool, when the operator has recorded a measurement.
        $other = (int) ($org?->setting('otherWorkspaceBytes', 0) ?? 0);
        if ($other > 0) {
            $byCategory[] = ['category' => 'OTHER_WORKSPACE', 'bytes' => $other];
        }
        usort($byCategory, static fn (array $a, array $b) => [$b['bytes'], $a['category']] <=> [$a['bytes'], $b['category']]);

        $used = array_sum(array_column($byCategory, 'bytes'));
        $pct = round($used / $pool * 1000) / 10;
        $lastBackup = self::lastBackupAt();

        return array_filter([
            'poolBytes' => $pool,
            'usedBytes' => $used,
            'usedPct' => $pct,
            'thresholds' => self::THRESHOLDS,
            'level' => self::level($pct),
            'byCategory' => $byCategory,
            'pendingTransfers' => MediaAsset::query()->whereIn('state', ['RECEIVING', 'SCANNING', 'TRANSFERRING'])->count(),
            'failedScans' => MediaAsset::query()->where('state', 'FAILED')->count(),
            'quarantined' => MediaAsset::query()->where('state', 'QUARANTINED')->count(),
            'outboxBacklog' => Outbox::backlog(),
            'lastBackupAt' => Api::ts($lastBackup),
            'driveUnavailable' => (bool) ($org?->setting('driveUnavailable', false) ?? false),
            'screenshotForecastBytesPerMonth' => self::SCREENSHOT_FORECAST_BYTES,
        ], static fn ($v) => $v !== null);
    }
}
