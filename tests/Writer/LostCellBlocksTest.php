<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-012, C2-W-088: a cell whose blocks have no spelling is lost on every path, so the table is written, read and linted in
 * one group pass, as it is without that cell.
 */
final class LostCellBlocksTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function tables(): array
    {
        return [
            'two paragraphs' => ['<tr><td><p>a</p><p>b</p></td></tr>'],
            'a list' => ['<tr><td><ul><li>a</li></ul></td></tr>'],
            'several cells' => [str_repeat('<tr><td><p>a</p><p>b</p></td><td><pre>x</pre></td></tr>', 3)],
            'the last row in a foot' => ['<tfoot><tr><td><p>a</p><p>b</p></td></tr></tfoot>'],
        ];
    }

    #[DataProvider('tables')]
    public function testATableWithSuchACellIsPassedOnce(string $lossy): void
    {
        $rows = str_repeat('<tr><td><code>k</code></td><td>it\'s &lt;a href="x"&gt; wait...</td><td>1.5</td></tr>', 5);
        self::assertSame(1, self::passes('<table>' . $rows . '</table>'));
        self::assertSame(1, self::passes('<table>' . $rows . $lossy . '</table>'));
    }

    private static function passes(string $html): int
    {
        $session = new WriteSession(new TextWriteContext(importing: true));
        $session->writeWithDiagnostics(Carve::importDocument($html)->tree, readsSupplied: false);

        return $session->groupPassesRun;
    }
}
