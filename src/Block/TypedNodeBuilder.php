<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;

/**
 * Block construction boundary. The parser names schema kinds through the generated enum;
 * stage G can replace the mutable compatibility nodes when the other consumers move.
 *
 * @internal
 */
final class TypedNodeBuilder
{
    public function container(NodeType $type): Node
    {
        return new Node($type->value, []);
    }

    public function leaf(NodeType $type, int $start, int $end): Node
    {
        return Node::at($type->value, $start, $end);
    }
}
