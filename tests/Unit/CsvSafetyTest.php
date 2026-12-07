<?php

namespace Tests\Unit;

use App\Support\Csv;
use PHPUnit\Framework\TestCase;

/** CSV exports cannot carry spreadsheet formulas (security review 2026-12-06). */
class CsvSafetyTest extends TestCase
{
    public function test_formula_cells_are_neutralised(): void
    {
        foreach (['=HYPERLINK("http://x","click")', '+cmd|"/c calc"!A1', '-2+3+cmd|x', '@SUM(A1:A2)', "\t=1", "\r=1"] as $bad) {
            $this->assertSame("'".$bad, Csv::cell($bad), $bad);
        }
    }

    public function test_numbers_phones_and_plain_text_stay_as_they_are(): void
    {
        $this->assertSame("'=\"\"&HYPERLINK(\"http://x\")", Csv::cell('=""&HYPERLINK("http://x")'), 'only a bare quoted text is let through');
        foreach (['-50', '-1,250.00', '+233 24 000 0000', '+233(0)24-000-0000', '0244000000', 'Ama Mensah', 'O-negative', '', '="001"', '="DM-0042"'] as $fine) {
            $this->assertSame($fine, Csv::cell($fine), $fine);
        }
        $this->assertSame(-50, Csv::cell(-50));
        $this->assertSame(12.5, Csv::cell(12.5));
        $this->assertNull(Csv::cell(null));
    }

    public function test_put_writes_a_safe_row(): void
    {
        $handle = fopen('php://memory', 'w+');
        Csv::put($handle, ['=1+1', 'Kofi', -3]);
        rewind($handle);

        $this->assertSame("'=1+1,Kofi,-3\n", stream_get_contents($handle));
    }
}
