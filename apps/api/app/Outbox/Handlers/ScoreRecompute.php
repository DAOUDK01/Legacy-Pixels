<?php

namespace App\Outbox\Handlers;

use App\Domain\Performance\ScoreSnapshots;
use App\Models\Employee;
use App\Models\OutboxEvent;
use Illuminate\Support\Str;

/**
 * Outbox handler for type "score.recompute" { employeeId }: other domains emit it when an input of
 * the score changed (approval, reopen, cancellation, work-log decision, attendance correction).
 *
 * Recomputes that employee's PROVISIONAL snapshot of the running month. Idempotent, so retries and
 * duplicate events are harmless. Frozen snapshots (FINAL, DISPUTED, OVERRIDDEN) are never changed;
 * earlier months are compared by the nightly `scores:compute` run.
 */
class ScoreRecompute
{
    public function __construct(private readonly ScoreSnapshots $snapshots) {}

    public function handle(array $payload, OutboxEvent $event): void
    {
        $employeeId = $payload['employeeId'] ?? null;
        if (! is_string($employeeId) || ! Str::isUuid($employeeId) || ! Employee::query()->whereKey($employeeId)->exists()) {
            return; // nothing to recompute; a malformed hint is not worth a retry
        }

        $this->snapshots->refreshCurrent($employeeId);
    }
}
