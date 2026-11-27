<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Csv;
use PHPUnit\Framework\TestCase;

/** Port of the portal's csv.test.ts — CSV formula-injection safety (specification section 16, AC10). */
class CsvTest extends TestCase
{
    public function test_neutralizes_formula_operators(): void
    {
        $this->assertSame('"\'=SUM(A1:A2)"', Csv::cell('=SUM(A1:A2)'));
        $this->assertSame('"\'+1"', Csv::cell('+1'));
        $this->assertSame('"\'-2"', Csv::cell('-2'));
        $this->assertSame('"\'@cmd"', Csv::cell('@cmd'));
        $this->assertSame("\"'\tx\"", Csv::cell("\tx"));
        $this->assertSame("\"'\rx\"", Csv::cell("\rx"));
        // Numbers are rendered first, so a negative number cannot start a formula either.
        $this->assertSame('"\'-2"', Csv::cell(-2));
        $this->assertSame('"\'-0.5"', Csv::cell(-0.5));
    }

    public function test_quotes_commas_quotes_and_newlines(): void
    {
        $this->assertSame('"a,""b"""', Csv::cell('a,"b"'));
        $this->assertSame("\"line1\nline2\"", Csv::cell("line1\nline2"));
        $this->assertSame('plain', Csv::cell('plain'));
        $this->assertSame('', Csv::cell(null));
        $this->assertSame('42', Csv::cell(42));
        $this->assertSame('8', Csv::cell(8.0));
        $this->assertSame('87.5', Csv::cell(87.5));
        $this->assertSame('true', Csv::cell(true));
        // A value that already starts with a quote is quoted so it survives a round trip.
        $this->assertSame('"\'quoted"', Csv::cell("'quoted"));
    }

    public function test_builds_a_document_with_crlf(): void
    {
        $csv = Csv::build([['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B']], [['a' => 1, 'b' => '=x']]);
        $this->assertSame("A,B\r\n1,\"'=x\"\r\n", $csv);
    }

    public function test_missing_cells_are_empty_and_dangerous_headers_are_neutralized(): void
    {
        $csv = Csv::build([['key' => 'a', 'label' => '=Header'], ['key' => 'b', 'label' => 'B']], [['a' => 'x'], ['a' => null, 'b' => '@y']]);
        $this->assertSame("\"'=Header\",B\r\nx,\r\n,\"'@y\"\r\n", $csv);
    }
}
