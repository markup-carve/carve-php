<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * @internal
 */
final class TypedPlacedRow
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param \MarkupCarve\Carve\Ast\Node\TableHead|\MarkupCarve\Carve\Ast\Node\TableBody|\MarkupCarve\Carve\Ast\Node\TableFoot $group
     * @param list<\MarkupCarve\Carve\Ast\Node\TableCell> $cells
     * @param list<int> $columns The column of the table grid that each cell starts in.
     * @param list<int> $slots The slot of the written row that each cell takes.
     */
    public function __construct(
        public readonly TableRow $row,
        public readonly TableHead|TableBody|TableFoot $group,
        public readonly array $cells,
        public array $columns,
        public array $slots,
    ) {
    }
}
