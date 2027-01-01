<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-145: the writer writes at most 1,000 columns for a `colspan` that no mark cell gives (carve#8944).
 */
final class ColspanLimit8944Test extends TestCase
{
    /**
     * @var int
     */
    private const HUGE = 100_000_000;

    /**
     * @var string
     */
    private const ROW = '/children/0/children/0/children/0/children/0';

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\Node\Document, string, list<string>}>
     */
    public static function documents(): array
    {
        $wide = '| a |' . str_repeat(' < |', 999) . " b |\n";
        $count = self::ROW . '/colspan';
        $marks = array_fill(0, 1499, new TableCell([], false, TableCellSpan::Colspan));

        return [
            // CC-9486 to CC-9490 and CC-9493
            'at the limit' => [self::document(self::pair(1000, 1001)), $wide, []],
            'above it' => [self::document(self::pair(1001, 1001)), $wide, [$count]],
            'a count no memory holds' => [self::document(self::pair(self::HUGE, 1001)), $wide, [$count]],
            'the largest integer' => [self::document(self::pair(PHP_INT_MAX, 1001)), $wide, [$count]],
            'columns of the supplied count' => [
                self::document(self::pair(1001, 1002)), $wide, ['/children/0/columns', $count],
            ],
            'marks of the tree' => [
                self::document(self::table(1501, [self::cell('a', 1500), ...$marks, self::cell('b')])),
                '| a |' . str_repeat(' < |', 1499) . " b |\n",
                [],
            ],
            // CC-9491
            'with a row span' => [
                self::document(self::table(1001, [self::cell('a', self::HUGE, 2), self::cell('b')], [self::cell('c')])),
                $wide . '| ^ |' . str_repeat(' < |', 999) . " c |\n",
                [$count],
            ],
            'in a quote' => [
                self::document(new BlockQuote([self::pair(self::HUGE, 1001)])), '> ' . $wide, ['/children/0' . $count],
            ],
            // The report stays where the document also loses a text, although each added mark reads back.
            'behind a lost text' => [
                new Document([new Paragraph([new Text("%% x\ny")]), self::pair(self::HUGE, 1001)]),
                "\\%% x\ny\n\n" . $wide,
                ['/children/0/children/0/value', '/children/1' . substr($count, 11)],
            ],
            // C2-X-049: the source of an extension stands for its fallback.
            'in the fallback of a source' => [self::document(self::extension(true)), "::: foo\ny\n:::\n", []],
            'in a fallback' => [
                self::document(self::extension(false)), $wide, ['/children/0', '/children/0/fallback/0' . substr($count, 11)],
            ],
            'in a slot, which is not written' => [
                self::document(new BlockExtension(
                    [],
                    'x.y',
                    [new Paragraph([new Text('f')])],
                    '1',
                    slots: new NodeSlots(['one' => [self::pair(self::HUGE, 1001)]]),
                )),
                "f\n",
                ['/children/0'],
            ],
            // C2-N-081: the source holds the directive alone.
            'in an expanded include' => [
                self::document(new IncludeNode('t', file: 't', children: [self::pair(self::HUGE, 1001)])), "{{ t }}\n", [],
            ],
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('documents')]
    public function testWritesAtMostTheLimit(Document $document, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics($document);

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics));
        if ($losses !== []) {
            $this->expectException(CarveWriteError::class);
        }
        self::assertSame($source, Carve::write($document));
    }

    public function testTheReportOnTheCountIsAFieldLoss(): void
    {
        $written = Carve::writeWithDiagnostics(self::document(self::pair(1001, 1001)));

        self::assertSame(['field-unspellable'], $written->codes());
    }

    /**
     * A mark cell is written as one column, so the size of its own count changes nothing.
     */
    public function testACountOfAMarkCellHasNoLimit(): void
    {
        $written = array_map(static function (int $count): array {
            $marks = array_fill(0, 3, new TableCell([], false, TableCellSpan::Colspan, $count));
            $result = Carve::writeWithDiagnostics(self::document(self::table(5, [self::cell('a'), ...$marks, self::cell('b')])));

            return [$result->source, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $result->diagnostics)];
        }, [5, self::HUGE]);

        self::assertSame("| a | < | < | < | b |\n", $written[0][0]);
        self::assertSame($written[0], $written[1]);
    }

    /**
     * A cell writes the text of a nested table, whose own report covers the count.
     */
    public function testATableInACellTakesNoMemoryForTheCount(): void
    {
        $nested = self::document(self::table(1, [new TableCell([self::pair(self::HUGE, 1001)], false)]));
        $written = Carve::writeWithDiagnostics($nested);

        self::assertSame("| a b |\n", $written->source);
        self::assertSame(['structure-unspellable'], array_values(array_unique($written->codes())));
    }

    /**
     * The escapes that join two cells lay the rows of the supplied tree out once more.
     */
    public function testJoinedCellsTakeNoMemoryForTheCount(): void
    {
        $link = new TableCell([new CellParagraph([new Link([new Text('x')], 'a`b')])], false);
        $written = Carve::writeWithDiagnostics(self::document(self::table(
            1001,
            [$link, self::cell('`c` ^[n]'), self::cell('a`b')],
            [self::cell('p'), self::cell('w', self::HUGE)],
        )));

        self::assertStringEndsWith("\n| p | w |" . str_repeat(' < |', 999) . "\n", $written->source);
        self::assertSame(
            ['/children/0/children/0/children/0/children/1', '/children/0/children/0/children/1/children/1/colspan'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    /**
     * The passes that escape backticks compare the source with the count that it was written from.
     */
    public function testBackticksAreEscapedAsAtTheLimit(): void
    {
        [$limit, $above] = array_map(static function (int $count): WriteResult {
            $link = new TableCell([new CellParagraph([new Link([new Text('x')], 'a`b')])], false);

            return Carve::writeWithDiagnostics(self::document(self::table(
                1002,
                [self::cell('`c` ^[n]', $count), self::cell('a`b'), $link],
                [self::cell('a`b'), self::cell('a`b')],
            )));
        }, [1000, self::HUGE]);
        $paths = static fn (WriteResult $written): array => array_map(
            static fn (Diagnostic $entry): ?string => $entry->path,
            $written->diagnostics,
        );

        self::assertSame($limit->source, $above->source);
        self::assertSame([self::ROW . '/colspan'], array_values(array_diff($paths($above), $paths($limit))));
        self::assertSame([], array_diff($paths($limit), $paths($above)));
    }

    /**
     * A cell below a row span stands beside it in each row that the written count covers.
     */
    public function testCellsStandBesideALongRowSpan(): void
    {
        $rows = [new TableRow([self::cell('a', null, 1001), self::cell('b')])];
        $rows = [...$rows, ...array_fill(0, 1000, new TableRow([self::cell('d')]))];
        $table = new Table([new TableBody($rows, rowHeadColumns: 1)], [new TableColumn(), new TableColumn()]);

        self::assertSame(1, substr_count(Carve::render(self::document($table)), '<th'));
    }

    /**
     * C2-H-058: the limit is the writer's; HTML has the count of the cell.
     */
    public function testRenderKeepsTheCount(): void
    {
        $source = '| a |' . str_repeat(' < |', 1499) . " b |\n";
        $rows = "| a |\n" . str_repeat("| ^ |\n", 1499) . "| b |\n";

        foreach ([$source, Carve::parse($source)] as $input) {
            self::assertStringContainsString('<td colspan="1500">a</td><td>b</td>', Carve::render($input));
        }
        foreach ([$rows, Carve::parse($rows)] as $input) {
            self::assertStringContainsString('<td rowspan="1500">a</td>', Carve::render($input));
        }
        self::assertStringContainsString(
            '<td colspan="100000000">a</td><td>b</td>',
            Carve::render(self::document(self::pair(self::HUGE, 1001))),
        );
    }

    private static function document(BlockContent $block): Document
    {
        return new Document([$block]);
    }

    private static function extension(bool $hasSource): BlockExtension
    {
        $source = $hasSource ? new BlockExtensionSource(BlockExtensionForm::Div, 'foo', "y\n") : null;

        return new BlockExtension([], 'x.y', [self::pair(self::HUGE, 1001)], '1', source: $source);
    }

    private static function pair(int $colspan, int $columns): Table
    {
        return self::table($columns, [self::cell('a', $colspan), self::cell('b')]);
    }

    /**
     * @param int $columns
     * @param list<\MarkupCarve\Carve\Ast\Node\TableCell> ...$rows
     */
    private static function table(int $columns, array ...$rows): Table
    {
        $body = new TableBody(array_map(static fn (array $cells): TableRow => new TableRow($cells), array_values($rows)));

        return new Table([$body], array_fill(0, $columns, new TableColumn()));
    }

    private static function cell(string $text, ?int $colspan = null, ?int $rowspan = null): TableCell
    {
        return new TableCell([new CellParagraph([new Text($text)])], false, null, $colspan, $rowspan);
    }
}
