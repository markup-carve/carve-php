<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadbackParse;
use MarkupCarve\Carve\Writer\TableRepair;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: beside a cell that a pipe table cannot hold, a row that stands in the form of its own write is not written again.
 */
final class TableSettledRowsTest extends TestCase
{
    /**
     * @var string
     */
    private const LOSSY = '<tr><td><p>a</p><p>b</p></td><td>x</td></tr>';

    /**
     * @return array<string, array{string, string|null}> The HTML of a row and its source.
     */
    public static function settled(): array
    {
        return [
            'plain text and nodes' => [
                '<tr><td><code>employee_0</code></td><td>Name 0: <b>bold</b> text</td></tr>',
                '| `employee_0` | Name 0: *bold* text |',
            ],
            'straight quotes' => ['<tr><td>it\'s</td><td>see "a_b"</td></tr>', '| it\\\'s | see \\"a_b\\" |'],
            'an ellipsis and a dash' => ['<tr><td>wait...</td><td>a -- b</td></tr>', '| wait\\... | a -\\- b |'],
            'two dots' => ['<tr><td>1..2</td><td>b</td></tr>', '| 1..2 | b |'],
            'a tag' => ['<tr><td>&lt;a href="x"&gt; b</td><td>c</td></tr>', '| \\<a href=\\"x\\"> b | c |'],
            'marks that open nothing' => ['<tr><td>2^3, a*b.</td><td>~3 {x} a|b</td></tr>', null],
        ];
    }

    #[DataProvider('settled')]
    public function testASettledRowIsNotWrittenAgain(string $row, ?string $source): void
    {
        $result = Carve::importDocument('<table>' . self::LOSSY . str_repeat($row, 20) . '</table>');
        if ($source !== null) {
            self::assertSame("| a b | x |\n" . str_repeat($source . "\n", 20), $result->source);
        }

        self::assertSame(0, self::rowsWrittenAgain($result->tree, $result->source));
    }

    public function testOnlyTheOpenRowsAreWrittenAgain(): void
    {
        $settled = str_repeat('<tr><td>it\'s</td><td>b</td></tr>', 20);
        $open = '<tr><td>=x= y</td><td>b</td></tr>';
        $result = Carve::importDocument('<table>' . self::LOSSY . $settled . $open . $settled . '</table>');

        self::assertStringContainsString("| \\=x= y | b |\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
        self::assertSame(1, self::rowsWrittenAgain($result->tree, $result->source));
    }

    /**
     * A cell that escapes an ellipsis escapes the other dots inside its words too, so such a row is written.
     */
    public function testARowWithAnotherDotBesideAnEllipsisIsWrittenAgain(): void
    {
        $result = Carve::importDocument('<table>' . self::LOSSY . '<tr><td>... 3.5 x</td><td>it\'s</td></tr></table>');

        self::assertSame("| a b | x |\n| \\... 3\\.5 x | it\\'s |\n", $result->source);
        self::assertSame(1, self::rowsWrittenAgain($result->tree, $result->source));
    }

    /**
     * @return array<string, array{string, string, string}> The HTML of a row, its source, and that source without an escape.
     */
    public static function open(): array
    {
        $long = str_repeat('a', 1500);

        return [
            'a dot behind code with a pipe' => [
                '<tr><td>... <code>x|y</code> 3.5</td><td>b</td></tr>', '| \\... `x|y` 3\\.5 | b |', '| \\... `x|y` 3.5 | b |',
            ],
            'a dot behind long code with a pipe' => [
                "<tr><td>... <code>{$long}|y</code> {$long} 3.5</td><td>b</td></tr>",
                "| \\... `{$long}|y` {$long} 3\\.5 | b |",
                "| \\... `{$long}|y` {$long} 3.5 | b |",
            ],
            'a text like an autolink' => [
                '<tr><td>x &lt; y &lt;a:b&gt;</td><td>b</td></tr>', '| x \\< y \\<a:b> | b |', '| x < y \\<a:b> | b |',
            ],
        ];
    }

    #[DataProvider('open')]
    public function testARowWhoseEscapesDependOnEachOtherIsWrittenAgain(string $row, string $source, string $open): void
    {
        $limit = (string)ini_set('pcre.backtrack_limit', '1000');
        $jit = (string)ini_set('pcre.jit', '0');
        try {
            $tree = Carve::importDocument('<table>' . self::LOSSY . $row . '</table>')->tree;

            self::assertSame("| a b | x |\n" . $source . "\n", self::repaired($tree, "| a b | x |\n" . $open . "\n", $rows)->source);
            self::assertSame(1, $rows);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    /**
     * @return array<string, array{string, string, string}> The HTML of a lossy row and a header row, and the source of that one.
     */
    public static function headers(): array
    {
        $nested = '<tr><td><table><tr><td></td></tr></table></td></tr>';

        return [
            'header cells' => [$nested, '<tr><th>"</th><th>~a~</th></tr>', '|= \\" |= \\~a~ |'],
            'a column span' => [$nested, '<tr><th>"</th><th colspan="2">~a~</th></tr>', '|= \\" |= \\~a~ | < |'],
        ];
    }

    /**
     * A header row that is written on its own opens the table, so it has other marks than behind the rows of the source.
     */
    #[DataProvider('headers')]
    public function testAnOpenHeaderRowKeepsTheMarksAndTakesItsEscapes(string $lossy, string $row, string $source): void
    {
        $result = Carve::importDocument('<table>' . $lossy . $row . '</table>');

        self::assertSame($source, explode("\n", $result->source)[1]);
        self::assertSame($result->source, Carve::format($result->source));
    }

    /**
     * The header row that opens the table keeps its place when it is written on its own.
     */
    public function testAnOpenFirstHeaderRowIsWrittenAlone(): void
    {
        $row = '<tr><td>it\'s</td><td>b</td></tr>';
        $result = Carve::importDocument('<table><tr><th>"</th><th>~a~</th></tr>' . self::LOSSY . str_repeat($row, 20) . '</table>');

        self::assertSame('|= \\" |= \\~a~ |', explode("\n", $result->source)[0]);
        self::assertSame(1, self::rowsWrittenAgain($result->tree, $result->source));
    }

    /**
     * An escape of the first write that the row does not need still goes, and one that lint asks for still comes.
     */
    public function testAnOpenRowStillTakesTheFormOfItsOwnWrite(): void
    {
        $tree = Carve::importDocument('<table>' . self::LOSSY . '<tr><td>=x= y</td><td>it\'s ~</td></tr></table>')->tree;
        foreach (['| =x= y | it\\\'s ~ |', '| \\=x\\= y | it\\\'s \\~ |'] as $row) {
            $written = self::repaired($tree, "| a b | x |\n" . $row . "\n", $rows);
            self::assertSame("| a b | x |\n| \\=x= y | it\\'s ~ |\n", $written->source);
        }
    }

    private static function rowsWrittenAgain(Document $tree, string $source): int
    {
        self::assertSame($source, self::repaired($tree, $source, $rows)->source);

        return $rows;
    }

    /**
     * @param-out int $rows
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param string $source A write of `$tree`.
     * @param int|null $rows How many rows the repair writes.
     */
    private static function repaired(Document $tree, string $source, ?int &$rows): WriteResult
    {
        $rows = 0;
        $repair = new TableRepair(
            new NodeRead(),
            static function (Document $tables, Layout $layout) use (&$rows): WriteResult {
                $rows += self::rows($tables);

                return Writer::writeWithDiagnostics($tables, $layout);
            },
            static fn (string $text): Document => (new ReadbackParse())->tree($text, true),
            false,
            static fn (Document $tables, Layout $layout): string => Writer::bareCandidate($tables, $layout)['source'],
        );

        return $repair->with($tree, new WriteResult($source, Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    private static function rows(Node $node): int
    {
        $count = 0;
        foreach ((new NodeRead())->childList($node) as $child) {
            $count += $child instanceof TableRow ? 1 : self::rows($child);
        }

        return $count;
    }
}
