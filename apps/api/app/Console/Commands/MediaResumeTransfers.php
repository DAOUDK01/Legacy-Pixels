<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\OutboxEvent;
use App\Support\Ctx;
use App\Support\Outbox;
use Illuminate\Console\Command;

/**
 * Recovery after a storage or scanner outage (specification section 29): uploads that are fully
 * received but still pending, and have no retry scheduled any more, are queued again. The pipeline
 * reconciles by logical asset id before it marks anything available.
 */
class MediaResumeTransfers extends Command
{
    protected $signature = 'media:resume-transfers {--minutes=10 : Only assets untouched for this long}';

    protected $description = 'Re-queue received uploads that are still waiting for scanning or transfer';

    public function handle(): int
    {
        $scheduled = [];
        foreach (OutboxEvent::query()->withoutGlobalScopes()->where('type', 'media.process')->where('status', 'PENDING')->get() as $event) {
            $scheduled[$event->payload['mediaId'] ?? ''] = true;
        }

        $resumed = 0;
        $stuck = MediaAsset::query()->withoutGlobalScopes()
            ->whereIn('state', ['SCANNING', 'TRANSFERRING'])
            ->where('updated_at', '<', now()->subMinutes(max(0, (int) $this->option('minutes'))))
            ->get();
        foreach ($stuck as $media) {
            if (isset($scheduled[$media->id])) {
                continue;
            }
            Ctx::forOrganization($media->organization_id, fn () => Outbox::emit('media.process', ['mediaId' => $media->id]));
            $resumed++;
        }

        $this->info("Re-queued {$resumed} pending media asset(s).");

        return self::SUCCESS;
    }
}
