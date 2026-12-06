<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The closed block facts needed to word a parse finding, independent of the AST representation.
 *
 * @internal
 */
final readonly class ParseMessageAnchor
{
    public function __construct(public NodeType $kind, public int $start, public int $end)
    {
    }
}
