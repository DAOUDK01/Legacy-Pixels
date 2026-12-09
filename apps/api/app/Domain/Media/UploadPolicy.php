<?php

namespace App\Domain\Media;

use App\Models\MediaAsset;
use Illuminate\Support\Facades\DB;

/**
 * Declarative upload rules (specification sections 7, 18 and 19): which categories the browser may
 * upload, which file names / declared types are refused, and whether the storage pool can take the file.
 * The declaration is only a first filter; the real bytes are checked again by ContentInspector.
 */
final class UploadPolicy
{
    /** Categories a portal user may create through POST /uploads (the others are server-generated). */
    public const UPLOADABLE_CATEGORIES = ['PROJECT_OUTPUT', 'PROJECT_REFERENCE'];

    /** Declared types that are executable, active content or an unapproved archive. */
    private const BLOCKED_MIME = [
        'application/x-msdownload', 'application/x-msdos-program', 'application/x-dosexec', 'application/x-executable',
        'application/vnd.microsoft.portable-executable', 'application/x-msi', 'application/x-sh', 'application/x-shellscript',
        'application/x-httpd-php', 'application/x-php', 'text/x-php', 'application/x-httpd-php-source',
        'text/x-python', 'text/x-python-script', 'application/x-python', 'application/x-python-code',
        'text/x-perl', 'application/x-perl', 'text/x-script.perl', 'text/x-ruby', 'application/x-ruby',
        'application/x-asp', 'text/asp', 'application/x-aspx', 'application/x-cgi', 'application/java-archive', 'application/vnd.android.package-archive',
        'application/x-apple-diskimage', 'application/x-iso9660-image',
        'text/html', 'application/xhtml+xml', 'application/javascript', 'text/javascript', 'application/x-javascript',
        'application/x-rar-compressed', 'application/vnd.rar', 'application/x-7z-compressed', 'application/x-tar',
        'application/gzip', 'application/x-gzip', 'application/x-bzip2', 'application/x-xz', 'application/vnd.ms-cab-compressed',
    ];

    /** Lower-case extension after the last dot, ignoring the trailing dots/spaces Windows strips. */
    public static function extension(string $name): string
    {
        $name = rtrim($name, ". \t");
        $dot = strrpos($name, '.');

        return $dot === false ? '' : strtolower(substr($name, $dot + 1));
    }

    public static function normalizeMime(?string $mime): string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));

        return $mime === '' ? 'application/octet-stream' : $mime;
    }

    /** True for a usable file name: no path separators, control characters or reserved endings. */
    public static function validName(string $name): bool
    {
        return $name !== ''
            && mb_strlen($name) <= 255
            && ! preg_match('#[\\\\/\x00-\x1F\x7F]#', $name)
            && ! in_array($name, ['.', '..'], true)
            && rtrim($name, '. ') !== '';
    }

    public static function blockedExtension(string $extension): bool
    {
        return in_array($extension, (array) config('portal.uploads.blocked_extensions', []), true)
            || in_array($extension, (array) config('portal.uploads.blocked_archives', []), true)
            || in_array($extension, (array) config('portal.uploads.blocked_scripts', []), true);
    }

    /**
     * The refused extension of a file name, or null when the name is acceptable. Besides the last
     * extension, every inner one is checked against the server-script list ("invoice.php.pdf",
     * "run.py.txt"), and a dot-file such as ".htaccess" counts as its own extension.
     */
    public static function blockedIn(string $name): ?string
    {
        $last = self::extension($name);
        if ($last !== '' && self::blockedExtension($last)) {
            return $last;
        }
        $scripts = (array) config('portal.uploads.blocked_scripts', []);
        $parts = explode('.', strtolower(rtrim($name, ". \t")));
        array_pop($parts); // the last extension (or the whole name) was handled above
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '' && in_array($part, $scripts, true)) {
                return $part;
            }
        }

        return null;
    }

    public static function blockedMime(string $mime): bool
    {
        return in_array($mime, self::BLOCKED_MIME, true);
    }

    public static function blockedMessage(string $extension): string
    {
        return ".{$extension} files are blocked (scripts such as .php, .aspx, .py and .pl, executables, web pages and unapproved archive types). Use .zip for archives.";
    }

    public static function maxBytes(): int
    {
        return (int) config('portal.uploads.max_bytes', 10 * 1024 ** 3);
    }

    public static function chunkBytes(): int
    {
        return max(1, (int) config('portal.uploads.chunk_bytes', 8 * 1024 * 1024));
    }

    /* ------------------------------------------------------------------ pool capacity (section 19) */

    public const CRITICAL_RATIO = 0.95;

    public static function poolBytes(): int
    {
        return (int) config('portal.storage.pool_bytes', 0);
    }

    /** Bytes the pool is committed to: stored media plus uploads that are still in flight. */
    public static function usedBytes(): int
    {
        return (int) MediaAsset::query()
            ->whereIn('state', [...MediaAsset::PENDING_STATES, 'AVAILABLE'])
            ->sum(DB::raw('COALESCE(actual_size, size_bytes)'));
    }

    /** At critical capacity only files up to this size are still accepted. */
    public static function criticalMaxBytes(): int
    {
        return (int) config('portal.storage.critical_max_intent_bytes', 64 * 1024 * 1024);
    }

    /**
     * Null when the pool can take a new file of $sizeBytes, otherwise the message to show the uploader.
     * Nothing is ever deleted to make room; existing task and draft metadata is untouched.
     */
    public static function capacityRefusal(int $sizeBytes): ?string
    {
        $pool = self::poolBytes();
        if ($pool <= 0) {
            return null;
        }
        $used = self::usedBytes();
        if ($used + $sizeBytes > $pool) {
            return 'Storage capacity is full, so this file cannot be accepted until space is freed. Your task and draft are unchanged.';
        }
        if ($used >= self::CRITICAL_RATIO * $pool && $sizeBytes > self::criticalMaxBytes()) {
            return sprintf(
                'Storage is at critical capacity (%d%% of the approved pool). Files larger than %s cannot be uploaded until space is freed. Your task and draft are unchanged.',
                (int) floor($used / $pool * 100),
                self::formatBytes(self::criticalMaxBytes()),
            );
        }

        return null;
    }

    public static function formatBytes(int $bytes): string
    {
        foreach (['GiB' => 1024 ** 3, 'MiB' => 1024 ** 2, 'KiB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return rtrim(rtrim(number_format($bytes / $size, 1, '.', ''), '0'), '.').' '.$unit;
            }
        }

        return $bytes.' bytes';
    }
}
