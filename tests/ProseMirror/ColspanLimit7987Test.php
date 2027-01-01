<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-145 in the editor bridge: no `colspan` sets the number of cells or columns that a save or a load builds.
 */
final class ColspanLimit7987Test extends TestCase
{
    /**
     * @var int
     */
    private const HUGE = 100_000_000;

    /**
     * @var string
     */
    private const COUNT = '/children/0/children/0/children/0/children/0/colspan';

    /**
     * @return array<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function editorDocuments(): array
    {
        $wide = '| a |' . str_repeat(' < |', 999) . " b |\n";
        $columns = static fn (int $count): array => ['columns' => array_fill(0, $count, ['type' => 'table_column'])];

        return [
            'at the limit' => [self::editor([[self::pm('a', 1000), self::pm('b')]]), $wide, []],
            'above it' => [self::editor([[self::pm('a', 1001), self::pm('b')]]), $wide, [self::COUNT]],
            'a count no memory holds' => [self::editor([[self::pm('a', self::HUGE), self::pm('b')]]), $wide, [self::COUNT]],
            'an imported table' => [
                self::editor([[self::pm('a', self::HUGE), self::pm('b')]], ['$bareSpans' => true]), $wide, [self::COUNT],
            ],
            'more listed columns' => [
                self::editor([[self::pm('a', self::HUGE), self::pm('b')]], $columns(1500)),
                $wide,
                ['/children/0/columns', self::COUNT],
            ],
            // A deleted column leaves its entry behind, which is no loss below the limit.
            'more listed columns below the limit' => [
                self::editor([[self::pm('a'), self::pm('b')]], $columns(3)), "| a | b |\n", [],
            ],
            'beside other spans' => [
                self::editor([[self::pm('x', 3), self::pm('a', self::HUGE), self::pm('b')], [self::pm('c', 1003), self::pm('d')]]),
                '| x | < | < ' . $wide
                    . '| c |' . str_repeat(' < |', 999) . " d |\n",
                [
                    '/children/0/children/0/children/0/children/1/colspan',
                    '/children/0/children/0/children/1/children/0/colspan',
                ],
            ],
            'with a row span' => [
                self::editor([[self::pm('a', self::HUGE, 2), self::pm('b')], [self::pm('c')]]),
                $wide . '| ^ |' . str_repeat(' < |', 999) . " c |\n",
                [self::COUNT],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $doc
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('editorDocuments')]
    public function testSavesAtMostTheLimit(array $doc, string $source, array $losses): void
    {
        $bridge = new ProseMirrorToCarve();
        self::assertSaved($doc, $source, $losses);
        if ($losses !== []) {
            $this->expectException(CarveWriteError::class);
        }

        self::assertSame($source, $bridge->convert($doc));
    }

    /**
     * The `^` cells of one column stand at one index (TableSpanCheck), which a row without `<` cells would shift.
     */
    public function testRowSpansBesideALimitedCountGiveAValidTree(): void
    {
        self::assertSaved(
            self::editor([
                [self::pm('a', 1001), self::pm('b', 1, 3)],
                [self::pm('c', 1001)],
                [self::pm('d', 1000), self::pm('e')],
            ]),
            '| a |' . str_repeat(' < |', 999) . " b |\n| c |" . str_repeat(' < |', 999) . " ^ |\n"
                . '| d |' . str_repeat(' < |', 999) . " ^ | e |\n",
            [self::COUNT, '/children/0/children/0/children/1/children/0/colspan'],
        );
    }

    public function testTheTreeKeepsTheCountWithoutMarks(): void
    {
        $table = (new ProseMirrorToCarve())->toTree(self::editor([[self::pm('a', self::HUGE), self::pm('b')]]))->children[0];

        self::assertInstanceOf(Table::class, $table);
        self::assertCount(1001, $table->columns);
        $row = $table->children[0]->children[0] ?? null;
        self::assertInstanceOf(TableRow::class, $row);
        self::assertCount(2, $row->children);
        self::assertInstanceOf(TableCell::class, $row->children[0]);
        self::assertSame(self::HUGE, $row->children[0]->colspan);
    }

    public function testLoadedMarksHaveNoLimit(): void
    {
        $source = '| a |' . str_repeat(' < |', 1499) . " b |\n";
        $doc = self::load(Carve::parse($source));
        self::assertSaved($doc, $source, []);

        $edited = $doc;
        $edited['content'][0]['content'][0]['content'][0]['content'][0]['content'][0]['text'] = 'A';
        self::assertSaved($edited, str_replace('a', 'A', $source), []);

        // A header toggle changes no span.
        $toggled = $doc;
        $toggled['content'][0]['content'][0]['content'][1]['type'] = 'tableHeader';
        self::assertSaved($toggled, str_replace('| b', '|= b', $source), []);

        $doc['content'][0]['content'][] = ['type' => 'tableRow', 'content' => [self::pm('c')]];
        self::assertSaved(
            $doc,
            '| a |' . str_repeat(' < |', 999) . " b |\n| c |\n",
            ['/children/0/columns', self::COUNT],
        );
    }

    public function testAnEditBelowLimitsTheLoadedMarksAbove(): void
    {
        $marks = str_repeat(' < |', 1000);
        $doc = self::load(Carve::parse("| a |{$marks}\n| b | < | c |\n"));
        $doc['content'][0]['content'][1]['content'][0]['attrs']['colspan'] = 1;

        self::assertSaved(
            $doc,
            '| a |' . str_repeat(' < |', 999) . "\n| b | c |\n",
            ['/children/0/columns', self::COUNT],
        );
    }

    /**
     * The columns of cells and marks each have a padding cell; only those of a limited count share one.
     */
    public function testATextInThePaddingIsOneCell(): void
    {
        $wide = '|' . str_repeat(' x |', 2001) . "\n";
        $doc = self::load(Carve::parse($wide . "| b |\n"));
        $row = &$doc['content'][0]['content'][1]['content'];
        self::assertCount(2001, $row);
        $row[2000]['content'] = self::pm('new')['content'];
        self::assertSaved($doc, $wide . "| b | new |\n", []);

        $doc = self::load(self::tree(1500));
        $row = &$doc['content'][0]['content'][2]['content'];
        self::assertSame(501, $row[1000]['attrs']['colspan']);
        // A column command changes the count.
        $row[1000]['attrs']['colspan'] = 502;
        $row[1000]['content'] = self::pm('new')['content'];
        self::assertStringEndsWith("| d | new |\n", (new ProseMirrorToCarve())->convertWithDiagnostics($doc)->source);
    }

    public function testRowsStayAlignedForAnyCount(): void
    {
        $rows = self::load(self::tree(3_000_000_000))['content'][0]['content'];

        self::assertSame(3_000_000_001 - 1 - 999, end($rows[2]['content'])['attrs']['colspan']);
    }

    /**
     * A row span that ended above does not count for the width of a short row, as in the kit.
     */
    public function testARowBehindAnEndedSpanIsPadded(): void
    {
        $source = "| A | B |\n| X | ^ |\n| D |\n";
        $doc = self::load(Carve::parse($source));

        self::assertSame([2, 1, 2], array_map(count(...), array_column($doc['content'][0]['content'], 'content')));
        self::assertTrue($doc['content'][0]['content'][2]['content'][1]['attrs']['carve']['$pad']);
        self::assertSame($source, (new ProseMirrorToCarve())->convert($doc));
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function counts(): array
    {
        return [
            'at the limit' => [1000, 1000, 1],
            'above it' => [1001, 1000, 2],
            'a count no memory holds' => [self::HUGE, 1000, self::HUGE - 999],
        ];
    }

    #[DataProvider('counts')]
    public function testLoadsAnyCount(int $colspan, int $pads, int $last): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $doc = self::load(self::tree($colspan));

        self::assertLessThan(20_000_000, memory_get_peak_usage() - $before);
        [$first, $covered, $short] = array_column($doc['content'][0]['content'], 'content');
        self::assertSame($colspan, $first[0]['attrs']['colspan']);
        self::assertCount(2, $first);
        // The row span of `a` holds the other columns of this row.
        self::assertCount(1, $covered);
        // The row stays as wide as the first one, with a limited number of padding cells.
        self::assertCount(1 + $pads, $short);
        self::assertSame($last, end($short)['attrs']['colspan'] ?? 1);
        self::assertTrue(end($short)['attrs']['carve']['$pad']);
        $marks = '| ^ |' . str_repeat(' < |', min($colspan, 1000) - 1);
        self::assertStringEndsWith(" b |\n$marks c |\n| d |\n", (new ProseMirrorToCarve())->convertWithDiagnostics($doc)->source);
    }

    /**
     * @param array<string, mixed> $doc
     * @param string $source
     * @param list<string> $losses
     */
    private static function assertSaved(array $doc, string $source, array $losses): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $saved = (new ProseMirrorToCarve())->convertWithDiagnostics($doc);

        self::assertLessThan(40_000_000, memory_get_peak_usage() - $before);
        self::assertSame($source, $saved->source);
        self::assertSame($losses, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $saved->diagnostics));
    }

    /**
     * @return array<string, mixed>
     */
    private static function load(Document $tree): array
    {
        /** @var array<string, mixed> $doc */
        $doc = json_decode(json_encode((new ProseMirrorRenderer())->render($tree), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return $doc;
    }

    /**
     * @param list<list<array<string, mixed>>> $rows
     * @param array<string, mixed> $carve
     *
     * @return array<string, mixed>
     */
    private static function editor(array $rows, array $carve = []): array
    {
        return [

            'type' => 'doc',
            'content' => [
                [
                    'type' => 'table',
                    'attrs' => ['carve' => $carve],
                    'content' => array_map(static fn (array $cells): array => ['type' => 'tableRow', 'content' => $cells], $rows),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pm(string $text, int $colspan = 1, int $rowspan = 1): array
    {
        return [
            'type' => 'tableCell',
            'attrs' => ['colspan' => $colspan, 'rowspan' => $rowspan],
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
        ];
    }

    private static function tree(int $colspan): Document
    {
        $cell = static function (string $text, ?int $columns = null, ?int $rows = null): TableCell {
            return new TableCell([new CellParagraph([new Text($text)])], false, null, $columns, $rows);
        };

        return new Document([
            new Table(
                [
                    new TableBody([
                        new TableRow([$cell('a', $colspan, 2), $cell('b')]),
                        new TableRow([$cell('c')]),
                        new TableRow([$cell('d')]),
                    ]),
                ],
                array_fill(0, 1001, new TableColumn()),
            ),
        ]);
    }
}
