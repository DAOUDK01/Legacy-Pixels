<?php

namespace App\Outbox\Handlers;

use App\Domain\Media\Storage\GoogleDriveBroker;
use App\Models\MediaAsset;
use App\Models\OutboxEvent;

/**
 * Outbox handler for "media.cleanup-orphan": removes a duplicate or unverifiable Drive file left by a
 * repeated transfer attempt. The file is deleted only if it carries the logical asset id and is not the
 * copy the database selected.
 */
class MediaCleanupOrphan
{
    public function handle(array $payload, OutboxEvent $event): void
    {
        $media = MediaAsset::query()->find($payload['mediaId'] ?? '');
        if ($media === null || empty($payload['driveId']) || empty($payload['fileId'])) {
            return;
        }
        app(GoogleDriveBroker::class)->removeOrphan($media, (string) $payload['driveId'], (string) $payload['fileId']);
    }
}
