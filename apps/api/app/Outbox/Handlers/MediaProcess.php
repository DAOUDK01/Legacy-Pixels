<?php

namespace App\Outbox\Handlers;

use App\Domain\Media\MediaPipeline;
use App\Jobs\MediaProcessJob;
use App\Models\OutboxEvent;

/**
 * Outbox handler for "media.process": scan and transfer a completely received upload.
 *
 * With the sync queue the pipeline runs right here, so a failure leaves the event pending and the
 * outbox retries it with backoff. With a real queue the work is handed to a worker on the "media"
 * queue (large transfers must not hold up a request or starve other traffic) and the job retries itself.
 */
class MediaProcess
{
    public function handle(array $payload, OutboxEvent $event): void
    {
        $mediaId = (string) ($payload['mediaId'] ?? '');
        if ($mediaId === '') {
            return;
        }
        if (config('queue.default') === 'sync') {
            app(MediaPipeline::class)->process($mediaId);

            return;
        }
        MediaProcessJob::dispatch($mediaId, (string) $event->organization_id)->onQueue('media');
    }
}
