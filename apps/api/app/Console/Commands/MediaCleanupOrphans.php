<?php

namespace App\Console\Commands;

use App\Domain\Media\Exceptions\DependencyUnavailable;
use App\Domain\Media\Storage\StorageBrokers;
use App\Models\MediaAsset;
use App\Models\UploadIntent;
use App\Support\Ctx;
use Illuminate\Console\Command;

/**
 * Removes stored objects that no database record points at (specification section 18): duplicates
 * left by repeated transfer attempts and objects of uploads that later failed, expired or were
 * quarantined. Only objects carrying the asset's own logical id are considered, the selected copy of an
 * available asset is always kept, and accepted work is never deleted to free space.
 */
class MediaCleanupOrphans extends Command
{
    protected $signature = 'media:cleanup-orphans {--days=7 : Look at transfers attempted in the last N days}';

    protected $description = 'Delete duplicate or abandoned stored objects of recent transfer attempts';

    public function handle(): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        // Only assets for which a transfer was actually attempted can have left objects behind.
        $mediaIds = UploadIntent::query()->withoutGlobalScopes()
            ->whereNotNull('attempt_id')->where('updated_at', '>=', $since)->pluck('media_id');

        $removed = 0;
        $checked = 0;
        foreach (MediaAsset::query()->withoutGlobalScopes()->whereIn('id', $mediaIds)->get() as $media) {
            if (in_array($media->state, MediaAsset::PENDING_STATES, true)) {
                continue; // in flight
            }
            try {
                $removed += Ctx::forOrganization($media->organization_id, fn () => StorageBrokers::default()->cleanupOrphans($media));
                $checked++;
            } catch (DependencyUnavailable $e) {
                $this->warn('Storage is unavailable; orphan cleanup will continue on the next run.');

                return self::FAILURE;
            }
        }

        $this->info("Checked {$checked} asset(s); removed {$removed} orphaned object(s).");

        return self::SUCCESS;
    }
}
