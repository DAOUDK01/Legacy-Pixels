<?php

namespace App\Domain\Media\Storage;

/**
 * Durable memory of an in-flight transfer (attempt id, provider session reference), so a worker that
 * restarts can ask the provider what it already holds instead of starting over. The contents are a
 * short-lived secret and must be stored encrypted.
 */
interface TransferJournal
{
    /** @return array<string,mixed>|null state saved by an earlier attempt, if any */
    public function load(): ?array;

    /** @param  array<string,mixed>  $state */
    public function save(array $state): void;

    public function clear(): void;
}
