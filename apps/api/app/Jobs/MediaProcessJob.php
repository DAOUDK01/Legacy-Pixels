<?php

namespace App\Jobs;

use App\Domain\Media\MediaPipeline;
use App\Support\Ctx;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Scan and transfer one upload on a queue worker. Retries with exponential backoff while storage or
 * the scanner is unavailable; the asset stays pending in the spool between attempts.
 */
class MediaProcessJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 10;

    public int $timeout = 7200;

    public function __construct(public readonly string $mediaId, public readonly string $organizationId) {}

    /** @return list<int> seconds between attempts */
    public function backoff(): array
    {
        return [30, 60, 120, 240, 480, 960, 1920, 3600, 3600];
    }

    public function handle(MediaPipeline $pipeline): void
    {
        Ctx::forOrganization($this->organizationId, fn () => $pipeline->process($this->mediaId));
    }
}
