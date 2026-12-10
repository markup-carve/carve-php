<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Node;

/**
 * A node and every node below it without source positions.
 *
 * @internal
 */
final class Unplaced
{
    /**
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     *
     * @return T
     */
    public function of(Node $node): Node
    {
        $copy = $this->placeless((new ChildListRewriter($this->unplaced(...)))->rewrite($node));
        assert($copy instanceof $node);

        return $copy;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function unplaced(array $nodes): array
    {
        return array_map($this->placeless(...), $nodes);
    }

    private function placeless(Node $node): Node
    {
        $node = $this->uncaptioned($node);
        if (!method_exists($node, 'withPos') || !property_exists($node, 'pos') || $node->pos === null) {
            return $node;
        }
        $copy = $node->withPos(null);

        return $copy instanceof Node ? $copy : $node;
    }

    /**
     * The rewriter edits child lists only, so a caption, a single child, keeps its position until here.
     */
    private function uncaptioned(Node $node): Node
    {
        if (
            !method_exists($node, 'withCaption') || !property_exists($node, 'caption') || !$node->caption instanceof Caption
            || $node->caption->pos === null
        ) {
            return $node;
        }
        $copy = $node->withCaption($node->caption->withPos(null));

        return $copy instanceof Node ? $copy : $node;
    }
}
