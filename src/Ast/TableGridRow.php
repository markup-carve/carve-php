<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * One row of `Carve::tableGrid()`: the row, its group and, per column, the cell that occupies the slot. A spanning
 * cell fills every slot it covers and a slot no cell reaches is null.
 */
final readonly class TableGridRow
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param \MarkupCarve\Carve\Ast\Node\TableHead|\MarkupCarve\Carve\Ast\Node\TableBody|\MarkupCarve\Carve\Ast\Node\TableFoot $group
     * @param array<int, \MarkupCarve\Carve\Ast\Node\TableCell|null> $cells
     */
    public function __construct(
        public TableRow $row,
        public TableHead|TableBody|TableFoot $group,
        public array $cells,
    ) {
    }
}
