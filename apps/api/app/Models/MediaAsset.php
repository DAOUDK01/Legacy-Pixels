<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

/** Logical media identity. Drive ids are internal references and are never sent to clients. */
class MediaAsset extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'media_assets';

    protected array $apiHidden = ['drive_id', 'file_id', 'parent_id', 'owner_type', 'owner_id', 'retention_until', 'deleted_at', 'actual_size', 'organization_id', 'updated_at'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'actual_size' => 'integer',
            'retention_until' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public const PENDING_STATES = ['INITIATED', 'RECEIVING', 'SCANNING', 'TRANSFERRING'];

    public function isAvailable(): bool
    {
        return $this->state === 'AVAILABLE';
    }

    public function toApi(): array
    {
        $row = $this->baseApi();
        if (in_array($this->state, ['INITIATED', 'RECEIVING'], true) && $this->size_bytes > 0) {
            $offset = UploadIntent::query()->where('media_id', $this->id)->orderByDesc('created_at')->value('offset_bytes');
            if ($offset !== null) {
                $row['progress'] = round(min(1, $offset / $this->size_bytes), 4);
            }
        }

        return $row;
    }
}
