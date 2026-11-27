<?php

namespace App\Domain\Media\Storage;

use App\Domain\Media\ByteSource;
use App\Domain\Media\Exceptions\StorageObjectMissing;
use App\Domain\Media\Exceptions\StorageUnavailable;
use App\Domain\Media\Exceptions\TransferFailed;
use App\Domain\Media\StorageBroker;
use App\Models\MediaAsset;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Development and test stand-in for the Shared Drives: finalized media on the private `media` disk,
 * laid out with the same hierarchy the Drive broker uses. The disk must be a local (non web-served) disk.
 */
final class LocalDiskBroker implements StorageBroker
{
    public const NAME = 'local';

    private const BLOCK = 1048576;

    public function name(): string
    {
        return self::NAME;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk((string) config('portal.storage.local_disk', 'media'));
    }

    public function put(MediaAsset $media, ByteSource $source, TransferJournal $journal): StoredObject
    {
        $location = MediaLocation::for($media);
        $directory = $location->path();
        $path = $directory.'/'.MediaLocation::objectName($media);
        $disk = $this->disk();

        try {
            // A previous attempt already stored this logical asset: reuse it instead of writing a duplicate.
            if ($disk->exists($path) && $disk->size($path) === $source->size() && $this->sha256Of($path) === $this->expectedHash($media, $source)) {
                return new StoredObject(self::NAME, $path, $directory, $source->size(), $media->sha256);
            }

            $attemptId = (string) Str::uuid();
            $journal->save(['attemptId' => $attemptId, 'path' => $path]);
            $temporary = $path.'.'.$attemptId.'.part';
            $disk->makeDirectory($directory);
            $handle = fopen($disk->path($temporary), 'wb');
            if ($handle === false) {
                throw new StorageUnavailable('The media disk is not writable.');
            }
            $hash = hash_init('sha256');
            $written = 0;
            try {
                foreach ($source->stream(0, null, self::BLOCK) as $block) {
                    if (fwrite($handle, $block) !== strlen($block)) {
                        throw new StorageUnavailable('The media disk is full or not writable.');
                    }
                    hash_update($hash, $block);
                    $written += strlen($block);
                }
            } finally {
                fclose($handle);
            }
            $sha256 = hash_final($hash);
            if ($written !== $source->size() || ($media->sha256 !== null && ! hash_equals($media->sha256, $sha256))) {
                $disk->delete($temporary);
                throw new TransferFailed('The stored copy does not match the uploaded bytes.');
            }
            $disk->move($temporary, $path);
        } catch (StorageUnavailable|TransferFailed $e) {
            throw $e;
        } catch (\League\Flysystem\FilesystemException|\ErrorException $e) {
            throw new StorageUnavailable('The media disk is unavailable.');
        }

        return new StoredObject(self::NAME, $path, $directory, $written, $sha256);
    }

    public function open(MediaAsset $media, int $offset = 0, ?int $length = null): iterable
    {
        $path = $this->pathOf($media);
        $disk = $this->disk();
        if (! $disk->exists($path)) {
            throw new StorageObjectMissing('The stored file is missing.');
        }
        $handle = $disk->readStream($path);
        if (! is_resource($handle)) {
            throw new StorageObjectMissing('The stored file is missing.');
        }
        if ($offset > 0) {
            fseek($handle, $offset);
        }

        return (static function () use ($handle, $length) {
            try {
                $remaining = $length;
                while (! feof($handle) && ($remaining === null || $remaining > 0)) {
                    $block = fread($handle, $remaining === null ? self::BLOCK : min(self::BLOCK, $remaining));
                    if ($block === false || $block === '') {
                        break;
                    }
                    if ($remaining !== null) {
                        $remaining -= strlen($block);
                    }
                    yield $block;
                }
            } finally {
                fclose($handle);
            }
        })();
    }

    public function stat(MediaAsset $media): ?StoredObject
    {
        $path = $this->pathOf($media);
        $disk = $this->disk();

        return $disk->exists($path) ? new StoredObject(self::NAME, $path, dirname($path), $disk->size($path)) : null;
    }

    public function delete(MediaAsset $media): void
    {
        $this->disk()->delete($this->pathOf($media));
    }

    public function cleanupOrphans(MediaAsset $media): int
    {
        $disk = $this->disk();
        $location = MediaLocation::for($media);
        $prefix = $location->path().'/'.$media->id;
        $keep = $media->state === 'AVAILABLE' && $media->drive_id === self::NAME ? $media->file_id : null;
        $removed = 0;
        foreach ($disk->files($location->path()) as $file) {
            if (str_starts_with($file, $prefix) && $file !== $keep) {
                $disk->delete($file);
                $removed++;
            }
        }

        return $removed;
    }

    /** Relative path recorded for the asset. Only paths this broker could have produced are accepted. */
    private function pathOf(MediaAsset $media): string
    {
        $path = (string) $media->file_id;
        if ($media->drive_id !== self::NAME || $path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\')
            || ! str_contains(basename($path), $media->id)) {
            throw new StorageObjectMissing('The stored file is missing.');
        }

        return $path;
    }

    private function expectedHash(MediaAsset $media, ByteSource $source): string
    {
        if ($media->sha256 !== null) {
            return $media->sha256;
        }
        $hash = hash_init('sha256');
        foreach ($source->stream() as $block) {
            hash_update($hash, $block);
        }

        return hash_final($hash);
    }

    private function sha256Of(string $path): string
    {
        $handle = $this->disk()->readStream($path);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $handle);
        fclose($handle);

        return hash_final($hash);
    }
}
