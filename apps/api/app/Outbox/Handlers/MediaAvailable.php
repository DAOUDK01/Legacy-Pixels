<?php

namespace App\Outbox\Handlers;

use App\Domain\Media\Spool;
use App\Models\MediaAsset;
use App\Models\OutboxEvent;

/**
 * Outbox handler for "media.available": emitted in the transaction that commits AVAILABLE, so the
 * temporary spool bytes are released only once the stored copy is durable and verified.
 */
class MediaAvailable
{
    public function handle(array $payload, OutboxEvent $event): void
    {
        $media = MediaAsset::query()->find($payload['mediaId'] ?? '');
        if ($media !== null && $media->state === 'AVAILABLE' && ! empty($payload['uploadId'])) {
            Spool::delete((string) $payload['uploadId']);
        }
    }
}
