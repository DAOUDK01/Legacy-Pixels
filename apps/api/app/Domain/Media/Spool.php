<?php

namespace App\Domain\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * Temporary upload spool (specification section 18). Every acknowledged chunk is one file named by
 * its start offset under `uploads/{uploadId}/`, encrypted with the application key when
 * `portal.uploads.encrypt_spool` is on. The disk is never web-served and holds bytes only until the
 * asset is transferred to permanent storage, quarantined, failed or expired.
 */
final class Spool
{
    private const ENCRYPTED = 'E1';

    private const PLAIN = 'P1';

    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('portal.uploads.spool_disk', 'spool'));
    }

    public static function dir(string $uploadId): string
    {
        return 'uploads/'.$uploadId;
    }

    private static function path(string $uploadId, int $start): string
    {
        return self::dir($uploadId).'/'.str_pad((string) $start, 20, '0', STR_PAD_LEFT).'.part';
    }

    /** Store one chunk. Re-sending a chunk overwrites the same file, so a retried write is harmless. */
    public static function write(string $uploadId, int $start, string $bytes): void
    {
        $payload = config('portal.uploads.encrypt_spool', true)
            ? self::ENCRYPTED.Crypt::encryptString($bytes)
            : self::PLAIN.$bytes;
        self::disk()->put(self::path($uploadId, $start), $payload);
    }

    /** Plaintext of the chunk that starts at $start. */
    public static function readPart(string $uploadId, int $start): string
    {
        $raw = (string) self::disk()->get(self::path($uploadId, $start));
        $marker = substr($raw, 0, 2);

        return match ($marker) {
            self::ENCRYPTED => Crypt::decryptString(substr($raw, 2)),
            self::PLAIN => substr($raw, 2),
            default => throw new Exceptions\SpoolCorrupt('Unreadable spool chunk.'),
        };
    }

    /** @return list<int> start offsets of the stored chunks, ascending */
    public static function partStarts(string $uploadId): array
    {
        $starts = [];
        foreach (self::disk()->files(self::dir($uploadId)) as $file) {
            $name = basename($file);
            if (str_ends_with($name, '.part') && ctype_digit($digits = substr($name, 0, -5))) {
                $starts[] = (int) $digits;
            }
        }
        sort($starts);

        return $starts;
    }

    public static function exists(string $uploadId): bool
    {
        return self::partStarts($uploadId) !== [];
    }

    public static function delete(string $uploadId): void
    {
        self::disk()->deleteDirectory(self::dir($uploadId));
    }

    /** Bytes currently held on the spool disk for one upload (ciphertext size). */
    public static function storedBytes(string $uploadId): int
    {
        $total = 0;
        foreach (self::disk()->files(self::dir($uploadId)) as $file) {
            $total += self::disk()->size($file);
        }

        return $total;
    }

    /** @return list<string> upload ids that have a spool directory */
    public static function uploadIds(): array
    {
        return array_values(array_map('basename', self::disk()->directories('uploads')));
    }

    /** Unix time of the most recent write for an upload, or null when it holds nothing. */
    public static function lastModified(string $uploadId): ?int
    {
        $latest = null;
        foreach (self::disk()->files(self::dir($uploadId)) as $file) {
            $latest = max($latest ?? 0, self::disk()->lastModified($file));
        }

        return $latest;
    }
}
