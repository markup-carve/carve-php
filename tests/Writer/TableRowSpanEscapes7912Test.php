<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a loss in one row takes no escapes from a row with a row span (carve-php#7912).
 */
final class TableRowSpanEscapes7912Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> ...$content
     *
     * @return array<string, mixed>
     */
    private static function cell(array $fields, array ...$content): array
    {
        $children = isset($fields['span']) ? [] : [['type' => 'cell_paragraph', 'children' => $content]];

        return ['type' => 'table_cell', 'header' => false, 'children' => $children] + $fields;
    }

    /**
     * @param array<array<string, mixed>> ...$rows The cells of each row.
     *
     * @return array<string, mixed>
     */
    private static function table(array ...$rows): array
    {
        $row = static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells];

        return [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => [['type' => 'table_body', 'children' => array_map($row, $rows)]],
        ];
    }

    /**
     * @param array<string, mixed> $document
     * @param string $source
     * @param array<string> $losses
     */
    private static function assertWritten(array $document, string $source, array $losses): void
    {
        $tree = Carve::decodeTree(json_encode($document + ['type' => 'document', 'astVersion' => '3.0'], JSON_THROW_ON_ERROR));
        $written = (new Writer())->writeWithDiagnostics($tree);
        $reports = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        );

        self::assertSame([$source, $losses], [$written->source, $reports]);
    }

    public function testLossKeepsTheEscapesOfRowsWithARowSpan(): void
    {
        $note = self::text('`c` ^[n]');
        $link = ['type' => 'link', 'href' => 'a`b', 'children' => [self::text('x')]];
        $cell = self::cell([], $note);
        $table = self::table(
            [self::cell(['rowspan' => 2], $note), $cell],
            [self::cell(['span' => 'rowspan']), $cell],
            [$cell, $cell],
            [self::cell([], $link), $cell],
        );
        $escaped = '\`c\` ^\[n]';

        self::assertWritten(
            ['children' => [$table]],
            "| $escaped | $escaped |\n| ^ | \\`c` ^\\[n] |\n| $escaped | $escaped |\n| [x](a`b) | `c` ^[n] |\n",
            [
                'structure-unspellable /children/0/children/0/children/3/children/0/children/0',
                'structure-unspellable /children/0/children/0/children/3/children/1',
            ],
        );
    }

    /**
     * A `^` below a cell of two columns with no `<` behind it joins nothing. Its row keeps the escapes of the other cells.
     */
    public function testRowWithAMarkThatJoinsNothingKeepsItsEscapes(): void
    {
        $q = self::cell([], self::text('q'));

        self::assertWritten(
            ['children' => [self::belowWideCell(['colspan' => 2], $q)]],
            "| q | q | < |\n| \\`c\\` ^\\[n] | ^ | q |\n| [x](a`b) | `c` ^[n] | q |\n",
            [
                'field-unspellable /children/0/children/0/children/1/children/1/span',
                'structure-unspellable /children/0/children/0/children/2/children/0/children/0',
                'field-unspellable /children/0/children/0/children/2/children/1/children/0/children/0/value',
                'field-unspellable /children/0/children/0/children/2/children/2/children/0/children/0/value',
            ],
        );
    }

    /**
     * C2-B-172: the `^` with one `<` behind it joins the cell of two columns, so its span has no loss.
     */
    public function testRowWithTheMarksOfAWiderCellKeepsItsEscapes(): void
    {
        self::assertWritten(
            ['children' => [self::belowWideCell(['colspan' => 2, 'rowspan' => 2], self::cell(['span' => 'colspan']))]],
            "| q | q | < |\n| \\`c` ^\\[n] | ^ | < |\n| [x](a`b) | \\`c` ^[n] | q |\n",
            [
                'structure-unspellable /children/0/children/0/children/2/children/0/children/0',
                'field-unspellable /children/0/children/0/children/2/children/1/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/2/children/2',
            ],
        );
    }

    /**
     * @param array<string, int> $counts The counts of the wider cell.
     * @param array<string, mixed> $behind The cell behind the `^`.
     *
     * @return array<string, mixed>
     */
    private static function belowWideCell(array $counts, array $behind): array
    {
        $note = self::text('`c` ^[n]');
        $link = ['type' => 'link', 'href' => 'a`b', 'children' => [self::text('x')]];
        $q = self::cell([], self::text('q'));

        return ['columns' => array_fill(0, 3, ['type' => 'table_column'])] + self::table(
            [$q, self::cell($counts, self::text('q')), self::cell(['span' => 'colspan'])],
            [self::cell([], $note), self::cell(['span' => 'rowspan']), $behind],
            [self::cell([], $link), self::cell([], $note), $q],
        );
    }
}
