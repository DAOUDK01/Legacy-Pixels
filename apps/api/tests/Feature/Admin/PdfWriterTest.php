<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\PdfWriter;
use PHPUnit\Framework\TestCase;

/** Port of the portal's pdf.test.ts — PDF report writer (specification section 16). */
class PdfWriterTest extends TestCase
{
    private function table(int $rows = 120): array
    {
        return [
            'title' => 'Payroll register',
            'meta' => 'Timezone Asia/Karachi | Generated 2026-11-26 | Policy v1 | FINAL',
            'watermark' => 'Exported by Ayesha Raza (Owner)',
            'columns' => [['key' => 'name', 'label' => 'Employee'], ['key' => 'net', 'label' => 'Net', 'align' => 'right']],
            'rows' => array_map(static fn (int $i) => ['name' => "Employee ($i) \\ test — x", 'net' => "{$i}000.00"], range(0, max(0, $rows - 1))),
        ];
    }

    public function test_produces_a_structurally_valid_pdf_with_a_correct_xref_table(): void
    {
        $pdf = PdfWriter::build($this->table());
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith('%%EOF', rtrim($pdf));

        $this->assertSame(1, preg_match('/startxref\n(\d+)/', $pdf, $m));
        $startxref = (int) $m[1];
        $this->assertSame('xref', substr($pdf, $startxref, 4));

        preg_match_all('/^(\d{10}) 00000 n $/m', substr($pdf, $startxref), $entries);
        $this->assertNotEmpty($entries[1]);
        foreach ($entries[1] as $i => $offset) {
            $this->assertStringStartsWith(($i + 1).' 0 obj', substr($pdf, (int) $offset));
        }
        // The xref section and the trailer agree on the number of objects (plus the free entry 0).
        $this->assertSame(1, preg_match('/xref\n0 (\d+)\n/', $pdf, $x));
        $this->assertSame(count($entries[1]) + 1, (int) $x[1]);
        $this->assertStringContainsString("/Size {$x[1]} /Root 1 0 R", $pdf);
    }

    public function test_stream_lengths_match_their_content(): void
    {
        $pdf = PdfWriter::build($this->table(60));
        preg_match_all('/<< \/Length (\d+) >>\nstream\n(.*?)\nendstream/s', $pdf, $streams, PREG_SET_ORDER);
        $this->assertNotEmpty($streams);
        foreach ($streams as $stream) {
            $this->assertSame((int) $stream[1], strlen($stream[2]));
        }
    }

    public function test_paginates_long_reports_and_escapes_pdf_special_characters(): void
    {
        $pdf = PdfWriter::build($this->table());
        $this->assertSame(1, preg_match('/\/Count (\d+)/', $pdf, $m));
        $pages = (int) $m[1];
        $this->assertGreaterThan(1, $pages);
        $this->assertSame((int) ceil(120 / PdfWriter::rowsPerPage()), $pages);
        $this->assertStringContainsString("Page $pages of $pages", $pdf);
        $this->assertStringContainsString('Employee \\(0\\) \\\\ test - x', $pdf);
        $this->assertStringContainsString('Exported by Ayesha Raza', $pdf);
        // Landscape A4 in a monospace font, on every page.
        $this->assertSame($pages, substr_count($pdf, '/MediaBox [0 0 842 595]'));
        $this->assertStringContainsString('/BaseFont /Courier ', $pdf);
        $this->assertStringContainsString('PAYROLL REGISTER', strtoupper($pdf));
    }

    public function test_empty_reports_and_non_latin_text_stay_valid(): void
    {
        $table = $this->table(0);
        $table['rows'] = [];
        $table['subtitle'] = 'Legacy Pixels Workforce · from: 2026-01-01';
        $table['footerNotes'] = ['Note with “curly quotes”, an ellipsis… and Urdu اردو'];
        $pdf = PdfWriter::build($table);
        $this->assertStringContainsString('No rows for these filters.', $pdf);
        $this->assertStringContainsString('/Count 1', $pdf);
        $this->assertStringContainsString("Workforce \xB7 from", $pdf); // middle dot kept as a single Latin-1 byte
        $this->assertStringContainsString('an ellipsis... and Urdu ????', $pdf);
        $this->assertSame('a\\(b\\)\\\\c', PdfWriter::esc('a(b)\\c'));
        // Every byte outside a stream header is printable Latin-1: nothing multi-byte leaked into the file.
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $pdf));
    }

    public function test_wide_tables_are_fitted_to_the_printable_width(): void
    {
        $columns = [];
        $row = [];
        foreach (range(1, 12) as $i) {
            $columns[] = ['key' => "c$i", 'label' => "Column $i"];
            $row["c$i"] = str_repeat('x', 60);
        }
        $pdf = PdfWriter::build(['title' => 'Wide', 'meta' => 'm', 'watermark' => 'w', 'columns' => $columns, 'rows' => [$row]]);
        preg_match_all('/Td \((x[^)]*)\) Tj/', $pdf, $lines);
        $this->assertNotEmpty($lines[1]);
        foreach ($lines[1] as $line) {
            $this->assertLessThanOrEqual(PdfWriter::maxChars(), strlen($line));
        }
        $this->assertStringContainsString('~', $lines[1][0]); // truncated cells are marked
    }
}
