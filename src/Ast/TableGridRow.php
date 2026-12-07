<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Generated\TableRow;

/**
 * One row of `Carve::tableGrid()`: the row, its group and, per column, the cell that occupies the slot. A spanning
 * cell fills every slot it covers and a slot no cell reaches is null.
 */
final readonly class TableGridRow
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\TableRow $row
     * @param \MarkupCarve\Carve\Ast\Node $group The `table_head`, `table_body` or `table_foot` the row is in.
     * @param array<int, \MarkupCarve\Carve\Ast\Generated\TableCell|null> $cells
     */
    public function __construct(
        public TableRow $row,
        public Node $group,
        public array $cells,
    ) {
    }
}
