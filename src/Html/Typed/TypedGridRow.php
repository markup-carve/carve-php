<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;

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
