<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\TableGridRow;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\FenceMarker;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The host helpers of carve-php#5255 and carve-php#5250: plain text, the expanded table grid and the safe fence.
 */
final class HostHelpersTest extends TestCase
{
    public function testPlainTextOfANodeAndAList(): void
    {
        $tree = Carve::parse("A :color[#ff8800] @bob *x* `c` \"q\"\\\nend\n");
        $paragraph = $tree->children[0] ?? null;
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame("A #ff8800 @bob x c \u{201C}q\u{201D} end", Carve::plainText($paragraph));
        $this->assertSame(Carve::plainText($paragraph), Carve::plainText($paragraph->children));
        $this->assertSame('', Carve::plainText([]));
    }

    public function testPlainTextAgreesWithTheRenderHost(): void
    {
        $seen = [];
        $renderer = static function (InlineExtension $node, RenderHost $host) use (&$seen): OutputNode {
            $fallback = $node->fallback ?? [];
            $seen[] = [$host->plainText($fallback), Carve::plainText($fallback)];

            return new Fragment();
        };
        $definition = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'product'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'shop.product',
                version: '1',
                fallback: $claim->fallbackInlines(),
            ),
            renderer: Closure::fromCallable($renderer),
        );
        Carve::render(":product[SKU-#1 @x *b* :color[#ff8800]]\n", ...Opts::render(['extensions' => [$definition]]));
        $this->assertNotSame([], $seen);
        $this->assertSame([['SKU-#1 @x b #ff8800', 'SKU-#1 @x b #ff8800']], $seen);
    }

    public function testTableGridFillsAColspanAndARowspan(): void
    {
        $grid = Carve::tableGrid($this->table("|= a |= b |= c |\n| x | < | y |\n| d | e | ^ |\n"));
        $this->assertSame([['a', 'b', 'c'], ['x', 'x', 'y'], ['d', 'e', 'y']], $this->texts($grid));
        $this->assertSame(
            ['table_head', 'table_body', 'table_body'],
            array_map(static fn (TableGridRow $r): string => $r->group->type()->value, $grid),
        );
        $this->assertSame($grid[1]->cells[0], $grid[1]->cells[1]);
        $this->assertSame($grid[1]->cells[2], $grid[2]->cells[2]);
    }

    public function testTableGridFillsARowspan(): void
    {
        $grid = Carve::tableGrid($this->table("| a | b |\n| ^ | c |\n| ^ | d |\n"));
        $this->assertSame([['a', 'b'], ['a', 'c'], ['a', 'd']], $this->texts($grid));
    }

    public function testTableGridPadsAShortRow(): void
    {
        $grid = Carve::tableGrid($this->table("| a | b | c |\n| d |\n"));
        $this->assertSame([['a', 'b', 'c'], ['d', null, null]], $this->texts($grid));
    }

    public function testTableGridReadsTheCountsOfASuppliedTree(): void
    {
        $cell = static fn (string $text, array $extra = []): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => [['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $text]]]],
        ] + $extra;
        $tree = Carve::decodeTree((string)json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column'], ['type' => 'table_column'], ['type' => 'table_column']],
                    'children' => [
                        [

                            'type' => 'table_body',
                            'children' => [
                                ['type' => 'table_row', 'children' => [$cell('a', ['colspan' => 2, 'rowspan' => 2]), $cell('b')]],
                                ['type' => 'table_row', 'children' => [$cell('c')]],
                                ['type' => 'table_row', 'children' => [$cell('d'), $cell('e'), $cell('f')]],
                            ],
                        ],
                    ],
                ],
            ],
        ]));
        $table = $tree->children[0] ?? null;
        $this->assertInstanceOf(Table::class, $table);
        $this->assertSame([['a', 'a', 'b'], ['a', 'a', 'c'], ['d', 'e', 'f']], $this->texts(Carve::tableGrid($table)));
    }

    public function testTableGridPlacesImportedCountsBesideMarks(): void
    {
        // carve-php#6686: a count no mark spells takes its slots in a table that has marks.
        $cell = static fn (?string $text, array $extra = []): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => $text === null ? [] : [['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $text]]]],
        ] + $extra;
        $grid = function (array ...$rows): array {
            $tree = Carve::decodeTree((string)json_encode([
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    [
                        'type' => 'table',
                        'columns' => [['type' => 'table_column'], ['type' => 'table_column'], ['type' => 'table_column']],
                        'children' => [
                            [
                                'type' => 'table_body',
                                'children' => array_map(
                                    static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells],
                                    $rows,
                                ),
                            ],
                        ],
                    ],
                ],
            ]));
            $table = $tree->children[0] ?? null;
            $this->assertInstanceOf(Table::class, $table);

            return $this->texts(Carve::tableGrid($table));
        };

        $this->assertSame(
            [['wide', 'wide', 'c'], ['a', 'a', 'd']],
            $grid([$cell('wide', ['colspan' => 2]), $cell('c')], [$cell('a'), $cell(null, ['span' => 'colspan']), $cell('d')]),
        );
        $this->assertSame(
            [['a', 'a', 'b'], ['a', 'a', 'c']],
            $grid([$cell('a', ['colspan' => 2, 'rowspan' => 2]), $cell('b')], [$cell(null, ['span' => 'rowspan']), $cell('c')]),
        );
    }

    /**
     * @return array<string, array{string, \MarkupCarve\Carve\Export\FenceMarker, string}>
     */
    public static function fences(): array
    {
        return [
            'plain' => ["a\nb\n", FenceMarker::Backtick, '```'],
            'inner three' => ["```\ncode\n```\n", FenceMarker::Backtick, '````'],
            'inner five indented' => ["   `````\n", FenceMarker::Backtick, '``````'],
            'a closer at any column' => ["one\n    `````\ntwo", FenceMarker::Backtick, '``````'],
            'a closer behind a tab' => ["\t ```\n", FenceMarker::Backtick, '````'],
            'run inside a line' => ["a ````` b\n", FenceMarker::Backtick, '```'],
            'tildes' => ["~~~~\n", FenceMarker::Tilde, '~~~~~'],
            'tildes ignore backticks' => ["`````\n", FenceMarker::Tilde, '~~~'],
        ];
    }

    #[DataProvider('fences')]
    public function testSafeCodeFence(string $content, FenceMarker $marker, string $expected): void
    {
        $this->assertSame($expected, Carve::safeCodeFence($content, $marker));
    }

    public function testSafeCodeFenceDefaultsToBackticks(): void
    {
        $this->assertSame('````', Carve::safeCodeFence("```\n"));
    }

    private function table(string $source): Table
    {
        $table = Carve::parse($source)->children[0] ?? null;
        $this->assertInstanceOf(Table::class, $table);

        return $table;
    }

    /**
     * @param array<int, array{
     *     row: \MarkupCarve\Carve\Ast\Node\TableRow,
     *     group: \MarkupCarve\Carve\Ast\Node,
     *     cells: array<int, \MarkupCarve\Carve\Ast\Node\TableCell|null>,
     * }> $grid
     *
     * @return array<int, array<int, string|null>>
     */
    private function texts(array $grid): array
    {
        $text = static fn (?TableCell $cell): ?string => $cell === null ? null : Carve::plainText($cell->children[0] ?? []);

        return array_map(static fn (TableGridRow $row): array => array_map($text, $row->cells), $grid);
    }
}
