<?php

namespace App\Domain\Admin;

/**
 * CSV builder with spreadsheet formula-injection protection (specification section 16, AC10).
 * Cells beginning with = + - @ TAB or CR are prefixed with a single quote; RFC 4180 quoting; CRLF rows.
 * Port of the portal's src/lib/csv.ts — the two must stay byte-for-byte compatible.
 */
final class Csv
{
    /** Leading characters a spreadsheet would interpret as the start of a formula. */
    private const DANGEROUS = ['=', '+', '-', '@', "\t", "\r"];

    /** String form of a scalar the way JavaScript's String() renders it (8.0 -> "8", true -> "true"). */
    public static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (is_nan($value)) {
                return 'NaN';
            }
            if (is_infinite($value)) {
                return $value > 0 ? 'Infinity' : '-Infinity';
            }
            if (floor($value) === $value && abs($value) < 1e15) {
                return sprintf('%d', $value);
            }

            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $s = self::text($value);
        if ($s !== '' && in_array($s[0], self::DANGEROUS, true)) {
            $s = "'".$s;
        }
        if (strpbrk($s, "\",\r\n") !== false || str_starts_with($s, "'")) {
            $s = '"'.str_replace('"', '""', $s).'"';
        }

        return $s;
    }

    /**
     * @param  list<array{key:string,label:string}>  $columns
     * @param  list<array<string,mixed>>  $rows
     */
    public static function build(array $columns, array $rows): string
    {
        $lines = [implode(',', array_map(static fn (array $c) => self::cell($c['label']), $columns))];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(static fn (array $c) => self::cell($row[$c['key']] ?? null), $columns));
        }

        return implode("\r\n", $lines)."\r\n";
    }
}
