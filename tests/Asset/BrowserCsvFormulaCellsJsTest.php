<?php

declare(strict_types=1);

namespace App\Tests\Asset;

use PHPUnit\Framework\TestCase;

/**
 * #850: the browser "Export CSV" ([data-csv-of] in maxeme.js) wrote a cell starting with = + - @
 * raw, so a tax class named =cmd|' /C calc'!A0 ran in a spreadsheet. quote() must neutralise it
 * the way the server's CsvExport does, and leave real numbers (a negative amount) alone.
 *
 * Executes the real quote() from the shipped file (the part between the csv-cell markers) in Deno's
 * no-permission sandbox.
 */
final class BrowserCsvFormulaCellsJsTest extends TestCase
{
    private const MAXEME_JS = __DIR__ . '/../../public/assets/js/maxeme.js';

    /** @return array<string, string> input => output of quote() */
    private function quoteAll(array $inputs): array
    {
        $js = (string) file_get_contents(self::MAXEME_JS);
        self::assertSame(1, preg_match('#// csv-cell:begin\n(.*?)// csv-cell:end#s', $js, $block), 'maxeme.js has no csv-cell block');

        $program = $block[1] . "\nconst inputs = " . json_encode($inputs, \JSON_THROW_ON_ERROR)
            . ";\nconsole.log(JSON.stringify(inputs.map((v) => quote(v))));";

        $out = json_decode(trim(DenoRuntime::run($program)), true, 512, \JSON_THROW_ON_ERROR);

        return array_combine($inputs, $out);
    }

    public function testFormulaLookingCellsAreWrittenAsText(): void
    {
        $got = $this->quoteAll([
            "=cmd|' /C calc'!A0",
            '+1+1',
            '@SUM(A1:A9)',
            '-2+3',
            "\t=1+1",
            "\r=1+1",
            '=HYPERLINK("http://evil","x")',
            '-cmd|x',
        ]);

        self::assertSame("'=cmd|' /C calc'!A0", $got["=cmd|' /C calc'!A0"]);
        self::assertSame("'+1+1", $got['+1+1']);
        self::assertSame("'@SUM(A1:A9)", $got['@SUM(A1:A9)']);
        self::assertSame("'-2+3", $got['-2+3']);
        self::assertSame("'\t=1+1", $got["\t=1+1"]);
        self::assertSame("\"'\r=1+1\"", $got["\r=1+1"]);
        self::assertSame('"\'=HYPERLINK(""http://evil"",""x"")"', $got['=HYPERLINK("http://evil","x")']);
        self::assertSame("'-cmd|x", $got['-cmd|x']);
    }

    public function testRealNumbersAndPlainTextAreUntouched(): void
    {
        $got = $this->quoteAll(['-12.50', '-$12.50', '$1,250.00', '12.5%', '-3', 'Oil change', '', 'Smith, John', 'a=b']);

        self::assertSame('-12.50', $got['-12.50']);
        self::assertSame('-$12.50', $got['-$12.50']);
        self::assertSame('"$1,250.00"', $got['$1,250.00']);
        self::assertSame('12.5%', $got['12.5%']);
        self::assertSame('-3', $got['-3']);
        self::assertSame('Oil change', $got['Oil change']);
        self::assertSame('', $got['']);
        self::assertSame('"Smith, John"', $got['Smith, John']);
        self::assertSame('a=b', $got['a=b']);
    }
}
