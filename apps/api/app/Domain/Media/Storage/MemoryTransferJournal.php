<?php

namespace App\Domain\Media\Storage;

/** Journal for one-shot server-side transfers that are simply repeated on failure. */
final class MemoryTransferJournal implements TransferJournal
{
    /** @param  array<string,mixed>|null  $state */
    public function __construct(private ?array $state = null) {}

    public function load(): ?array
    {
        return $this->state;
    }

    public function save(array $state): void
    {
        $this->state = $state;
    }

    public function clear(): void
    {
        $this->state = null;
    }
}
