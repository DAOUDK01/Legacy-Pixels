<?php

namespace App\Domain\Payroll;

/**
 * CSV writer for payroll exports (specification section 16): RFC 4180 quoting plus formula-injection
 * protection, so a display name such as "=HYPERLINK(...)" opens as text in a spreadsheet.
 */
final class RegisterCsv
{
    public static function cell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $text = "'".$text;
        }

        return preg_match('/[",\n\r]/', $text) === 1 ? '"'.str_replace('"', '""', $text).'"' : $text;
    }

    /** @param list<list<mixed>> $rows */
    public static function render(array $rows): string
    {
        return implode("\r\n", array_map(static fn (array $row) => implode(',', array_map(self::cell(...), $row)), $rows));
    }
}
