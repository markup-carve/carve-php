<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\StrayCode;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteResult;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /**
     * @return array<string, array{string, bool}> The cells of a row beside the lossy one, and whether they can lose something.
     */
    public static function rows(): array
    {
        return [
            'plain text' => ['<td><code>k_0</code></td><td>a <b>b</b> c</td>', true],
            'punctuation' => ['<td>it\'s 1... x</td><td>&lt;a href="x"&gt; =x= y</td>', true],
            'two code spans' => ['<td><code>a</code><code>b</code></td><td>c</td>', false],
        ];
    }

    /**
     * Where the tree with the text of such blocks in place is written without a loss, no other loss is hidden. The passes
     * that look for one then give the same result without their reads.
     */
    #[DataProvider('rows')]
    public function testAWriteThatLosesOnlyBlocksHidesNothing(string $cells, bool $onlyBlocks): void
    {
        $rows = str_repeat('<tr>' . $cells . '</tr>', 3);
        $tree = Carve::importDocument('<table><tr><td><p>a</p><p>b</p></td></tr>' . $rows . '</table>')->tree;
        $session = new WriteSession(new TextWriteContext(importing: true));
        $write = static fn (Document $part): WriteResult => $session->writeWithDiagnostics($part, readsSupplied: false);
        $written = $write($tree);

        self::assertNotSame([], $written->diagnostics);
        self::assertSame($onlyBlocks, $session->losesOnlyBlocks($written));
        self::assertFalse($session->losesOnlyBlocks(new WriteResult($written->source, [])));
        self::assertEquals(self::settled($tree, $write, null), self::settled($tree, $write, $session->losesOnlyBlocks(...)));
    }

    /**
     * C2-W-117: the text of such a block loses the blank at its start, which is a loss of its own.
     *
     * @param array<int, array<string, string>> $before
     * @param int $index
     */
    #[TestWith([[], 0])]
    #[TestWith([[['type' => 'soft_break']], 1])]
    public function testABlankAtTheStartOfALostBlockIsReported(array $before, int $index): void
    {
        $paragraph = static fn (array $inlines): array => ['type' => 'paragraph', 'children' => $inlines];
        $first = [...$before, ['type' => 'text', 'value' => ' a']];
        $cell = [

            'type' => 'table_cell',
            'header' => false,
            'children' => [
                $paragraph($first), $paragraph([['type' => 'text', 'value' => 'z']]),
            ],
        ];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];
        $table = ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]]));
        $written = Carve::writeWithDiagnostics($tree);
        $at = '/children/0/children/0/children/0/children/0';

        self::assertSame("| a z |\n", $written->source);
        self::assertSame([$at, $at . '/children/0/children/' . $index . '/value'], array_column($written->diagnostics, 'path'));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Writer\WriteResult $write
     * @param (\Closure(\MarkupCarve\Carve\Writer\WriteResult): bool)|null $losesOnlyBlocks
     */
    private static function settled(Document $tree, Closure $write, ?Closure $losesOnlyBlocks): WriteResult
    {
        return (new StrayCode())->without($tree, $write, $losesOnlyBlocks);
    }

    private static function passes(string $html): int
    {
        $session = new WriteSession(new TextWriteContext(importing: true));
        $session->writeWithDiagnostics(Carve::importDocument($html)->tree, readsSupplied: false);

        return $session->groupPassesRun;
    }
}
