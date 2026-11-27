<?php

namespace App\Console\Commands;

use App\Domain\Media\Spool;
use App\Domain\Media\UploadService;
use App\Models\MediaAsset;
use App\Models\MediaTicket;
use App\Models\UploadIntent;
use App\Support\Ctx;
use Illuminate\Console\Command;

/**
 * Upload housekeeping (specification section 18): unfinished uploads past their lifetime become
 * EXPIRED and their spool bytes are removed; spool bytes that are no longer needed (the asset is stored,
 * quarantined, expired or failed) are removed within 24 hours even if the immediate cleanup was missed.
 * Uploads that are fully received and waiting for storage are never touched.
 */
class MediaExpireUploads extends Command
{
    protected $signature = 'media:expire-uploads';

    protected $description = 'Expire stale upload intents and remove spool bytes that are no longer needed';

    public function handle(UploadService $uploads): int
    {
        $expired = 0;
        $stale = UploadIntent::query()->withoutGlobalScopes()
            ->whereNull('completed_at')->where('expires_at', '<', now())
            ->whereIn('media_id', MediaAsset::query()->withoutGlobalScopes()->whereIn('state', ['INITIATED', 'RECEIVING'])->select('id'))
            ->get();
        foreach ($stale as $intent) {
            $expired += Ctx::forOrganization($intent->organization_id, fn () => $uploads->expireStale($intent)) ? 1 : 0;
        }

        $removed = 0;
        $dayAgo = now()->subDay();
        foreach (Spool::uploadIds() as $uploadId) {
            $intent = UploadIntent::query()->withoutGlobalScopes()->find($uploadId);
            $media = $intent ? MediaAsset::query()->withoutGlobalScopes()->find($intent->media_id) : null;
            $modified = Spool::lastModified($uploadId);
            $old = $modified === null || $modified < $dayAgo->getTimestamp();

            $obsolete = match (true) {
                $media === null => $old, // stray directory without an upload record
                in_array($media->state, ['AVAILABLE', 'QUARANTINED', 'EXPIRED', 'DELETED'], true) => true,
                $media->state === 'FAILED' => $media->updated_at === null || $media->updated_at->lt($dayAgo),
                default => false, // receiving, or received and pending scan / transfer
            };
            if ($obsolete) {
                Spool::delete($uploadId);
                $removed++;
            }
        }

        $tickets = MediaTicket::query()->withoutGlobalScopes()->where('expires_at', '<', $dayAgo)->delete();

        $this->info("Expired {$expired} upload(s); removed {$removed} spool director(ies) and {$tickets} old download ticket(s).");

        return self::SUCCESS;
    }
}
