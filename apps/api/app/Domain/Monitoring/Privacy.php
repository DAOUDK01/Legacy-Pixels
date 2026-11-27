<?php

namespace App\Domain\Monitoring;

/**
 * Data minimisation for ingested telemetry (specification section 11). Only an executable name and
 * a bare domain are ever kept: no paths, command lines, window titles, URL paths, queries or
 * fragments. Anything else an agent sends is simply never read.
 */
final class Privacy
{
    /** Send domain only: strip scheme, credentials, port, path, query and fragment. */
    public static function domainOnly(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = mb_strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        $host = parse_url(str_contains($value, '://') ? $value : 'https://'.$value, PHP_URL_HOST);
        if (! is_string($host)) {
            return null;
        }
        $host = rtrim($host, '.');

        return preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host) === 1 ? $host : null;
    }

    /** Executable name only: directories and command-line arguments are dropped. */
    public static function executable(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(.*?\.exe)(?=$|["\'\s])/i', $value, $m) === 1) {
            $value = $m[1]; // "C:\Apps\Tool.exe" --open secret.psd  ->  C:\Apps\Tool.exe
        } else {
            $value = preg_split('/\s+(?=[-\/])/', $value)[0] ?? $value; // tool --flag  ->  tool
        }
        $value = trim((string) preg_replace('#^.*[\\\\/]#', '', $value), " \"'");

        return $value === '' ? null : mb_substr($value, 0, 120);
    }
}
