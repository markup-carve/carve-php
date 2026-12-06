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
    /**
     * One blank node per kind for this parse; a clone costs about a third of a constructor call.
     *
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    private array $blanks = [];

    public function container(NodeType $type): Node
    {
        $node = clone ($this->blanks[$type->value] ??= Node::of($type));
        $node->children = [];

        return $node;
    }

    public function leaf(NodeType $type, int $start, int $end): Node
    {
        $node = clone ($this->blanks[$type->value] ??= Node::of($type));
        $node->start = $start;
        $node->end = $end;

        return $node;
    }
}
