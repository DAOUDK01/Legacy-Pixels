<?php

namespace App\Domain\Admin;

/**
 * Minimal dependency-free PDF writer for tabular reports (specification section 16: PDF reports apply
 * the same authorization scope as CSV). Produces landscape A4 pages in a monospace font so columns
 * align, with a header, metadata line, identifying watermark and page numbers on every page.
 * Port of the portal's src/lib/pdf.ts.
 */
final class PdfWriter
{
    private const PAGE_W = 842; // A4 landscape, points

    private const PAGE_H = 595;

    private const MARGIN = 36;

    private const FONT_SIZE = 7.5;

    private const LINE_H = 10;

    private const CHAR_W = self::FONT_SIZE * 0.6; // Courier advance width

    /** Characters that fit across the printable width. */
    public static function maxChars(): int
    {
        return (int) floor((self::PAGE_W - self::MARGIN * 2) / self::CHAR_W);
    }

    /** Body rows per page. */
    public static function rowsPerPage(): int
    {
        $headerBlock = 4; // title, subtitle/meta lines before the table

        return intdiv(self::PAGE_H - self::MARGIN * 2, self::LINE_H) - $headerBlock - 4;
    }

    /**
     * PDF string literal escaping. The output is WinAnsi (Latin-1) bytes: characters the standard font
     * cannot show are replaced, then backslash and parentheses are escaped.
     */
    public static function esc(string $s): string
    {
        $out = '';
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if (($cp >= 0x20 && $cp <= 0x7E) || ($cp >= 0xA0 && $cp <= 0xFF)) {
                $byte = chr($cp);
                $out .= match ($byte) {
                    '\\' => '\\\\',
                    '(' => '\\(',
                    ')' => '\\)',
                    default => $byte,
                };
            } else {
                $out .= match ($ch) {
                    '—', '–' => '-',
                    '…' => '...',
                    '’' => "'",
                    default => '?',
                };
            }
        }

        return $out;
    }

    private static function fit(string $value, int $width, string $align = 'left'): string
    {
        $v = mb_strlen($value) > $width ? mb_substr($value, 0, max(0, $width - 1)).'~' : $value;
        $pad = str_repeat(' ', max(0, $width - mb_strlen($v)));

        return $align === 'right' ? $pad.$v : $v.$pad;
    }

    private static function cellText(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return $value === null ? '-' : Csv::text($value);
    }

    /** Column widths proportional to content, capped to the printable width. @return list<int> */
    private static function layout(array $columns, array $rows): array
    {
        $widths = [];
        foreach ($columns as $c) {
            $max = mb_strlen($c['label']);
            foreach ($rows as $row) {
                $max = max($max, mb_strlen(self::cellText($row, $c['key'])));
            }
            $widths[] = min(40, $max);
        }
        $total = array_sum($widths) + count($columns) - 1;
        $maxChars = self::maxChars();
        while ($total > $maxChars && $widths !== []) {
            $i = array_search(max($widths), $widths, true);
            if ($widths[$i] <= 6) {
                break;
            }
            $widths[$i]--;
            $total--;
        }

        return $widths;
    }

    private static function num(int|float $n): string
    {
        return floor($n) == $n ? (string) (int) $n : rtrim(rtrim(sprintf('%.3F', $n), '0'), '.');
    }

    /**
     * @param  array{title:string,subtitle?:?string,meta:string,watermark:string,columns:list<array{key:string,label:string,align?:string}>,rows:list<array<string,mixed>>,footerNotes?:list<string>}  $t
     * @return string raw PDF bytes
     */
    public static function build(array $t): string
    {
        $columns = array_values($t['columns']);
        $rows = array_values($t['rows']);
        $widths = self::layout($columns, $rows);

        $headerCells = [];
        foreach ($columns as $i => $c) {
            $headerCells[] = self::fit(mb_strtoupper($c['label']), $widths[$i], $c['align'] ?? 'left');
        }
        $header = implode(' ', $headerCells);
        $rule = str_repeat('-', min(self::maxChars(), mb_strlen($header)));

        $body = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $i => $c) {
                $cells[] = self::fit(self::cellText($row, $c['key']), $widths[$i], $c['align'] ?? 'left');
            }
            $body[] = implode(' ', $cells);
        }
        if ($body === []) {
            $body[] = 'No rows for these filters.';
        }

        $topY = self::PAGE_H - self::MARGIN;
        $chunks = array_chunk($body, self::rowsPerPage());
        $notes = $t['footerNotes'] ?? [];
        $watermark = self::esc($t['watermark']);
        $pageCount = count($chunks);

        $streams = [];
        foreach ($chunks as $pi => $lines) {
            $ops = [];
            $text = static function (int|float $x, int|float $y, int|float $size, string $s, string $font = 'F1') use (&$ops): void {
                $ops[] = 'BT /'.$font.' '.self::num($size).' Tf '.self::num($x).' '.self::num($y).' Td ('.self::esc($s).') Tj ET';
            };
            // Watermark (light grey, diagonal) identifies the person and time of export.
            $ops[] = 'q 0.88 g';
            $ops[] = 'BT /F2 28 Tf 0.866 0.5 -0.5 0.866 170 140 Tm ('.$watermark.') Tj ET';
            $ops[] = 'Q 0 g';
            $y = $topY;
            $text(self::MARGIN, $y, 13, $t['title'], 'F2');
            $y -= 16;
            if (! empty($t['subtitle'])) {
                $text(self::MARGIN, $y, 8, $t['subtitle']);
                $y -= self::LINE_H;
            }
            $text(self::MARGIN, $y, 7, $t['meta']);
            $y -= self::LINE_H * 1.6;
            $text(self::MARGIN, $y, self::FONT_SIZE, $header);
            $y -= self::LINE_H * 0.8;
            $text(self::MARGIN, $y, self::FONT_SIZE, $rule);
            $y -= self::LINE_H;
            foreach ($lines as $line) {
                $text(self::MARGIN, $y, self::FONT_SIZE, $line);
                $y -= self::LINE_H;
            }
            if ($pi === $pageCount - 1) {
                $y -= self::LINE_H * 0.5;
                foreach ($notes as $note) {
                    $text(self::MARGIN, $y, 6.5, $note);
                    $y -= self::LINE_H * 0.9;
                }
            }
            $ops[] = 'BT /F1 6.5 Tf '.self::MARGIN.' '.(self::MARGIN - 14).' Td ('.$watermark.'  |  Page '.($pi + 1).' of '.$pageCount.') Tj ET';
            $streams[] = implode("\n", $ops);
        }

        // Object layout: 1 catalog, 2 pages, 3 Courier, 4 Courier-Bold, then (page, content) pairs.
        $pageIds = [];
        foreach (array_keys($streams) as $i) {
            $pageIds[] = 5 + $i * 2;
        }
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids ['.implode(' ', array_map(static fn (int $id) => "$id 0 R", $pageIds)).'] /Count '.count($pageIds).' >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>',
        ];
        foreach ($streams as $i => $stream) {
            $pageId = $pageIds[$i];
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::PAGE_W.' '.self::PAGE_H.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.($pageId + 1).' 0 R >>';
            $objects[$pageId + 1] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }
        ksort($objects);
        $size = count($objects) + 1;

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($out);
            $out .= "$id 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 $size\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= str_pad((string) $offset, 10, '0', STR_PAD_LEFT)." 00000 n \n";
        }
        $out .= "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

        return $out;
    }
}
