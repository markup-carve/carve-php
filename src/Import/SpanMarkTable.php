<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;

/**
 * The table of an imported grid as `SpanMarks` reads it: its groups, rows and cells with their header flags and span
 * fields, and no blocks, so the marks reach neither the blocks nor a nested table.
 *
 * @internal
 */
final class SpanMarkTable
{
    /**
     * @var array<string, class-string<\MarkupCarve\Carve\Ast\Generated\TableHead|\MarkupCarve\Carve\Ast\Generated\TableFoot>>
     */
    private const GROUP_CLASSES = ['table_head' => TableHead::class, 'table_foot' => TableFoot::class];

    /**
     * @param array<array{type: string, rows: array<array<array<string, mixed>>>}> $grid
     */
    public function table(array $grid): Table
    {
        $groups = [];
        foreach ($grid as $group) {
            $rows = [];
            foreach ($group['rows'] as $cells) {
                $rows[] = new TableRow(array_values(array_map($this->cell(...), $cells)));
            }
            $groups[] = new (self::GROUP_CLASSES[$group['type']] ?? TableBody::class)($rows);
        }

        return new Table($groups, []);
    }

    /**
     * @param array<string, mixed> $cell
     */
    private function cell(array $cell): TableCell
    {
        $span = $cell['span'] ?? null;

        return new TableCell(
            [],
            ($cell['header'] ?? false) === true,
            is_string($span) ? TableCellSpan::tryFrom($span) : null,
            is_int($cell['colspan'] ?? null) ? $cell['colspan'] : null,
            is_int($cell['rowspan'] ?? null) ? $cell['rowspan'] : null,
        );
    }
}
