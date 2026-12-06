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
            'a mark count overrides a supplied count on its axis' => [
                [[$cell('a', ['colspan' => 3]), $colMark]],
                2,
                '<tr><td colspan="2">a</td></tr>',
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
}
