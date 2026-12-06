<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;

/**
 * A row group as a table writes it: its element, the group node whose attributes it takes, and its rows.
 *
 * @internal
 */
final readonly class TypedRowGroup
{
    /**
     * @param string $tag `thead`, `tbody` or `tfoot`.
     * @param \MarkupCarve\Carve\Html\Typed\TypedGridRow $carrier A row of the group node whose attributes the element takes.
     * @param array<\MarkupCarve\Carve\Html\Typed\TypedGridRow> $rows
     */
    public function __construct(public string $tag, private TypedGridRow $carrier, public array $rows)
    {
    }

    public function node(): TableHead|TableBody|TableFoot
    {
        return $this->carrier->group;
    }
}
