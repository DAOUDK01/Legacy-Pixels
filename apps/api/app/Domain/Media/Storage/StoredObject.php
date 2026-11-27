<?php

namespace App\Domain\Media\Storage;

/** A verified object in permanent storage. The ids are internal references and are never sent to clients. */
final class StoredObject
{
    public function __construct(
        public readonly string $driveId,
        public readonly string $fileId,
        public readonly ?string $parentId,
        public readonly int $size,
        public readonly ?string $sha256 = null,
    ) {}
}
