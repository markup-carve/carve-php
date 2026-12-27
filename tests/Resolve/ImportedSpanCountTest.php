<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Resolve;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\SourcePatch\SourcePatchStatus;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use MarkupCarve\Carve\Writer\ReadbackPrint;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-093, C2-A-162: a table can hold counts its marks spell beside imported ones.
 */
final class ImportedSpanCountTest extends TestCase
{
    public function testSourcePatchDoesNotDropANewSpan(): void
    {
        $source = "| a | < | b |\n| c | d |\n";
        $parsed = Carve::parseWithLayout($source);
        $tree = self::arrayOf($parsed->tree);
        $tree['children'][0]['children'][0]['children'][1]['children'][0]['colspan'] = 2;

        $result = Carve::createSourcePatch(new SourceSnapshot($source, $parsed->tree, $parsed->layout), self::document($tree));

        // The mark the count needs would be a cell of its own, which the target does not have.
        self::assertSame(SourcePatchStatus::Unresolved, $result->status);
        self::assertNull($result->patch);
        self::assertNotSame([], $result->diagnostics);
    }

    /**
     * @return array<string, array{list<string>, bool}>
     */
    public static function counts(): array
    {
        return [
            // Rows of cells: `<` and `^` are marks, a letter with digits is a cell with its colspan and rowspan.
            'derived colspan' => [['a21 < b', 'c d e'], true],
            'derived rowspan' => [['a12 b', '^ c'], true],
            'imported colspan beside a mark' => [['a < b', 'c21 d'], false],
            'imported rowspan beside a mark' => [['a < b12', 'c d'], false],
            'derived rowspan behind an imported colspan' => [['a21 b12', 'c d ^'], false],
            'rowspan above a mark that joins nothing' => [['a22 < b', '^ c d'], false],
        ];
    }

    /**
     * @param list<string> $rows
     * @param bool $derived Whether the tree without its counts is the same document.
     */
    #[DataProvider('counts')]
    public function testEqualitySkipsOnlyDerivedCounts(array $rows, bool $derived): void
    {
        $tree = self::table($rows);
        $bare = self::table(array_map(static fn (string $row): string => (string)preg_replace('/\d/', '', $row), $rows));

        self::assertSame($derived, TreeEquality::equal($tree, $bare));
        self::assertSame($derived, TreeEquality::same($tree, $bare));
        self::assertSame($derived, TreeEquality::fingerprint($tree) === TreeEquality::fingerprint($bare));
        self::assertSame(TreeEquality::fingerprint($tree), TreeEquality::fingerprintParts($tree, [])[0]);

        $prints = new ReadbackPrint(new ReadonlyInput());
        $node = self::document($tree);
        self::assertSame(TreeEquality::fingerprint((new ReadonlyInput())->tree($node)), $prints->print($node));
        self::assertSame($derived, $prints->proven($node, self::document($bare)));
    }

    public function testAWholeFloatIsACount(): void
    {
        $tree = self::table(['a < b']);
        $tree['children'][0]['children'][0]['children'][0]['children'][0]['colspan'] = 2.0;

        self::assertTrue(TreeEquality::equal($tree, self::table(['a < b'])));
    }

    public function testAHugeWholeFloatStillTakesItsColumns(): void
    {
        $cell = ['type' => 'table_cell', 'children' => []];
        $tree = static fn (float|int $wide, bool $tall): array => [

            'type' => 'table',
            'children' => [
                [
                    'type' => 'table_body',
                    'children' => [
                        [

                            'type' => 'table_row',
                            'children' => [
                                ['colspan' => $wide] + $cell,
                                $cell,
                                ($tall ? ['rowspan' => 2.0] : []) + $cell,
                            ],
                        ],
                        ['type' => 'table_row', 'children' => [['colspan' => 2] + $cell, ['span' => 'rowspan'] + $cell]],
                    ],
                ],
            ],
        ];

        foreach ([2 ** 53, 2.0 ** 53, 1e300] as $wide) {
            self::assertFalse(TreeEquality::equal($tree($wide, true), $tree($wide, false)));
        }
    }

    public function testWideImportedSpansTakeNoEntryPerColumn(): void
    {
        $cell = ['type' => 'table_cell', 'children' => []];
        $wide = ['colspan' => 1000, 'rowspan' => 2] + $cell;
        $tree = [

            'type' => 'table',
            'children' => [
                [
                    'type' => 'table_body',
                    'children' => [
                        ['type' => 'table_row', 'children' => array_fill(0, 2100, $wide)],
                        ['type' => 'table_row', 'children' => [$cell, ['span' => 'colspan'] + $cell]],
                    ],
                ],
            ],
        ];
        memory_reset_peak_usage();
        $before = memory_get_usage();
        TreeEquality::fingerprint($tree);

        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testACountOnAJoinedMarkIsIgnoredBesideAnImportedSpanToo(): void
    {
        $cell = ['type' => 'table_cell', 'children' => []];
        $mark = ['span' => 'colspan'] + $cell;
        $tree = static fn (array $first, array ...$rows): array => [

            'type' => 'table',
            'children' => [
                [
                    'type' => 'table_body',
                    'children' => [['type' => 'table_row', 'children' => [$cell, $first, $mark]], ...$rows],
                ],
            ],
        ];
        $imported = ['type' => 'table_row', 'children' => [['colspan' => 2] + $cell]];

        self::assertTrue(TreeEquality::equal($tree(['colspan' => 2] + $mark), $tree($mark)));
        self::assertTrue(TreeEquality::equal($tree(['colspan' => 2] + $mark, $imported), $tree($mark, $imported)));
    }

    public function testAMarkedRowSpanKeepsItsLengthBesideAnImportedCount(): void
    {
        $rows = ['a b c', ...array_fill(0, 1000, '^ d e'), 'f21 g'];

        self::assertStringContainsString('<td rowspan="1001">a</td>', Carve::render(self::document(self::table($rows))));
    }

    public function testLargeImportedSpansTakeNoSlotEach(): void
    {
        $tree = self::table(['a b c d e f', 'g < h', ...array_fill(0, 1000, 'i')]);
        foreach ([0, 1, 2, 3, 4] as $at) {
            $tree['children'][0]['children'][0]['children'][0]['children'][$at] += ['colspan' => 1000, 'rowspan' => 1000];
        }
        $before = memory_get_usage();
        memory_reset_peak_usage();
        TreeEquality::fingerprint($tree);

        // The five spans cover five million slots.
        self::assertLessThan(16_000_000, memory_get_peak_usage() - $before);
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function rendered(): array
    {
        return [
            'imported colspan below a mark' => [
                ['a < b', 'c21 d'],
                '<tr><td colspan="2">a</td><td>b</td></tr><tr><td colspan="2">c</td><td>d</td></tr>',
            ],
            'imported rowspan beside a mark' => [
                ['a12 b', 'c', 'd e', '^ f'],
                '<tr><td rowspan="2">a</td><td>b</td></tr><tr><td>c</td></tr>'
                . '<tr><td rowspan="2">d</td><td>e</td></tr><tr><td>f</td></tr>',
            ],
            'a mark below a cell of two columns joins nothing' => [
                ['a < b', '^ c d'],
                '<tr><td colspan="2">a</td><td>b</td></tr><tr><td>c</td><td>d</td></tr>',
            ],
            'a mark beside a row span from above joins nothing' => [
                ['a b c', '^ < d'],
                '<tr><td rowspan="2">a</td><td>b</td><td>c</td></tr><tr><td>d</td></tr>',
            ],
        ];
    }

    /**
     * @param list<string> $rows
     * @param string $expected
     */
    #[DataProvider('rendered')]
    public function testHtmlKeepsImportedCounts(array $rows, string $expected): void
    {
        $html = Carve::render(self::document(self::table($rows)));

        self::assertSame("<table><tbody>{$expected}</tbody></table>", preg_replace('/\n */', '', $html));
    }

    /**
     * @param list<string> $rows
     *
     * @return array<mixed>
     */
    private static function table(array $rows): array
    {
        $children = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach (explode(' ', $row) as $cell) {
                $cells[] = match ($cell) {
                    '<' => ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []],
                    '^' => ['type' => 'table_cell', 'header' => false, 'span' => 'rowspan', 'children' => []],
                    default => self::cell($cell),
                };
            }
            $children[] = ['type' => 'table_row', 'children' => $cells];
        }

        return [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'table', 'columns' => [], 'children' => [['type' => 'table_body', 'children' => $children]]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function cell(string $cell): array
    {
        $counts = strlen($cell) > 1 ? ['colspan' => (int)$cell[1], 'rowspan' => (int)$cell[2]] : [];

        return [

            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $cell[0]]]],
            ],
        ] + array_filter($counts, static fn (int $count): bool => $count > 1);
    }

    /**
     * @return array<mixed>
     */
    private static function arrayOf(Document $tree): array
    {
        return (array)json_decode(Carve::encodeTree($tree), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $tree
     */
    private static function document(array $tree): Document
    {
        return Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR));
    }
}
