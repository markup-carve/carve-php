<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * C2-A-093, C2-A-135, C2-H-058 (carve-php#6686): on a supplied tree, a count the span marks give is derived again
 * from the marks, and a count on a cell no mark joins in that axis is an imported span and is written.
 */
final class SuppliedSpanCountsTest extends RenderTestCase
{
    public function testMarksWithoutEligibleNeighborsDoNotJoin(): void
    {
        $cell = static fn (?string $text, ?string $span = null): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => $text === null ? [] : [['type' => 'cell_paragraph', 'children' => [self::t($text)]]],
        ] + ($span === null ? [] : ['span' => $span]);
        $row = static fn (array ...$cells): array => ['type' => 'table_row', 'children' => $cells];
        $group = static fn (string $type, array ...$rows): array => ['type' => $type, 'children' => $rows];
        $table = static fn (array ...$groups): array => [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => $groups,
        ];
        $cases = [
            [
                $table(
                    $group('table_head', $row($cell('h'), $cell('i'))),
                    $group('table_body', $row($cell(null, 'rowspan'), $cell('b'))),
                ),
                "<table>\n  <thead>\n    <tr><td>h</td><td>i</td></tr>\n  </thead>\n"
                . "  <tbody>\n    <tr><td>b</td></tr>\n  </tbody>\n</table>",
            ],
            [
                $table($group(
                    'table_body',
                    $row($cell('a'), $cell('b')),
                    $row($cell(null, 'rowspan'), $cell(null, 'colspan')),
                )),
                "<table>\n  <tbody>\n    <tr><td rowspan=\"2\">a</td><td>b</td></tr>\n    <tr></tr>\n  </tbody>\n</table>",
            ],
            [
                $table($group(
                    'table_body',
                    $row($cell('a'), $cell(null, 'colspan')),
                    $row($cell(null, 'rowspan'), $cell('b')),
                )),
                "<table>\n  <tbody>\n    <tr><td colspan=\"2\">a</td></tr>\n    <tr><td>b</td></tr>\n  </tbody>\n</table>",
            ],
            [
                $table($group(
                    'table_body',
                    $row($cell('a') + ['colspan' => 2]),
                    $row($cell(null, 'rowspan'), $cell('b')),
                )),
                "<table>\n  <tbody>\n    <tr><td colspan=\"2\">a</td></tr>\n    <tr><td>b</td></tr>\n  </tbody>\n</table>",
            ],
        ];
        foreach ($cases as [$tree, $expected]) {
            $this->assertSame($expected, self::html(self::doc($tree)));
        }
    }

    /**
     * @return array<string, array{0: array<array<array<string, mixed>>>, 1: int, 2: string}>
     */
    public static function tables(): array
    {
        $cell = static fn (?string $text, array $fields = []): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => $text === null ? [] : [['type' => 'cell_paragraph', 'children' => [self::t($text)]]],
        ] + $fields;
        $colMark = $cell(null, ['span' => 'colspan']);
        $rowMark = $cell(null, ['span' => 'rowspan']);

        return [
            'imported colspan beside a colspan mark' => [
                [[$cell('wide', ['colspan' => 2]), $cell('c')], [$cell('a'), $colMark, $cell('d')]],
                3,
                "<tr><td colspan=\"2\">wide</td><td>c</td></tr>\n    <tr><td colspan=\"2\">a</td><td>d</td></tr>",
            ],
            'imported rowspan beside a rowspan mark' => [
                [[$cell('tall', ['rowspan' => 2]), $cell('b')], [$cell('x')], [$cell('c'), $cell('d')], [$rowMark, $cell('e')]],
                2,
                "<tr><td rowspan=\"2\">tall</td><td>b</td></tr>\n    <tr><td>x</td></tr>\n    "
                . "<tr><td rowspan=\"2\">c</td><td>d</td></tr>\n    <tr><td>e</td></tr>",
            ],
            'a count its marks spell' => [
                [[$cell('a', ['colspan' => 2]), $colMark]],
                2,
                '<tr><td colspan="2">a</td></tr>',
            ],
            'an imported rowspan reserves the columns its marks span' => [
                [[$cell('a', ['rowspan' => 2]), $colMark, $cell('b')], [$cell('c')]],
                3,
                "<tr><td rowspan=\"2\" colspan=\"2\">a</td><td>b</td></tr>\n    <tr><td>c</td></tr>",
            ],
            'a rowspan mark under an imported colspan keeps its columns' => [
                [[$cell('a', ['colspan' => 2, 'rowspan' => 2]), $cell('b')], [$rowMark, $cell('c')]],
                3,
                "<tr><td rowspan=\"2\" colspan=\"2\">a</td><td>b</td></tr>\n    <tr><td>c</td></tr>",
            ],
            'an imported rowspan stays beside a colspan mark' => [
                [[$cell('a', ['rowspan' => 2]), $colMark], [$cell('b')]],
                2,
                "<tr><td rowspan=\"2\" colspan=\"2\">a</td></tr>\n    <tr><td>b</td></tr>",
            ],
        ];
    }

    /**
     * @param array<array<array<string, mixed>>> $rows
     * @param int $columns
     * @param string $expected
     */
    #[DataProvider('tables')]
    public function testCounts(array $rows, int $columns, string $expected): void
    {
        $table = [
            'type' => 'table',
            'columns' => array_fill(0, $columns, ['type' => 'table_column']),
            'children' => [
                [
                    'type' => 'table_body',
                    'children' => array_map(static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells], $rows),
                ],
            ],
        ];

        $this->assertSame("<table>\n  <tbody>\n    " . $expected . "\n  </tbody>\n</table>", self::html(self::doc($table)));
    }

    public function testImportedCountsPlaceTheCellsAfterThem(): void
    {
        $cell = static fn (?string $text, array $fields = []): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => $text === null ? [] : [['type' => 'cell_paragraph', 'children' => [self::t($text)]]],
        ] + $fields;
        $row = static fn (array ...$cells): array => ['type' => 'table_row', 'children' => $cells];
        $table = [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column'], ['type' => 'table_column', 'align' => 'right']],
            'children' => [
                [
                    'type' => 'table_body',
                    'rowHeadColumns' => 2,
                    'children' => [
                        $row($cell('wide', ['colspan' => 2]), $cell('c')),
                        $row($cell('a'), $cell(null, ['span' => 'colspan']), $cell('d')),
                        $row($cell('tall', ['rowspan' => 2]), $cell('e'), $cell('f')),
                        $row($cell('g'), $cell('h')),
                    ],
                ],
            ],
        ];
        $right = ' style="text-align: right;"';
        $expected = "<table>\n  <tbody>\n"
            . "    <tr><th colspan=\"2\" scope=\"row\">wide</th><td{$right}>c</td></tr>\n"
            . "    <tr><th colspan=\"2\" scope=\"row\">a</th><td{$right}>d</td></tr>\n"
            . "    <tr><th rowspan=\"2\" scope=\"row\">tall</th><th scope=\"row\">e</th><td{$right}>f</td></tr>\n"
            . "    <tr><th scope=\"row\">g</th><td{$right}>h</td></tr>\n"
            . "  </tbody>\n</table>";

        $this->assertSame($expected, self::html(self::doc($table)));
    }
}
