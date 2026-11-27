<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class UploadIntent extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'upload_intents';

    /** Internal broker state: never serialized to clients. */
    protected array $apiHidden = ['transfer_ref', 'hash_state', 'attempt_id', 'client_hash', 'synthetic', 'organization_id'];

    protected function casts(): array
    {
        return [
            'offset_bytes' => 'integer',
            'chunk_bytes' => 'integer',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'transfer_ref' => 'encrypted',
            'synthetic' => 'boolean',
        ];
    }

    /** Still accepting bytes: not finalized and inside its lifetime. */
    public function isOpen(): bool
    {
        return $this->completed_at === null && $this->expires_at !== null && $this->expires_at->isFuture();
    }
}
