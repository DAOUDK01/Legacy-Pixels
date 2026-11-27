<?php

namespace App\Domain\Media\Storage;

use App\Models\UploadIntent;

/** Transfer journal kept on the upload intent: `transfer_ref` is encrypted at rest, `attempt_id` names the attempt. */
final class IntentTransferJournal implements TransferJournal
{
    public function __construct(private readonly UploadIntent $intent) {}

    public function load(): ?array
    {
        $raw = $this->intent->fresh()?->transfer_ref;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($state) ? $state : null;
    }

    public function save(array $state): void
    {
        $this->intent->forceFill([
            'transfer_ref' => json_encode($state),
            'attempt_id' => $state['attemptId'] ?? $this->intent->attempt_id,
        ])->save();
    }

    public function clear(): void
    {
        $this->intent->forceFill(['transfer_ref' => null])->save();
    }
}
