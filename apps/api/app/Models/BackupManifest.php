<?php

namespace App\Models;

class BackupManifest extends BaseModel
{
    protected $table = 'backup_manifests';

    protected function casts(): array
    {
        return [
            'taken_at' => 'datetime',
            'verified_at' => 'datetime',
            'size_bytes' => 'integer',
        ];
    }
}
