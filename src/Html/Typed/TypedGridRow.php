<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;

/**
 * A table row with the row group it stands in.
 *
 * @internal
 */
final readonly class TypedGridRow
{
    public function __construct(public TableRow $row, public TableHead|TableBody|TableFoot $group)
    {
    }
}
