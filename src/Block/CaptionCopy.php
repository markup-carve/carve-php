<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Node;

/**
 * A caption and every node below it without source positions.
 *
 * @internal
 */
final class CaptionCopy
{
    public function of(Caption $caption): Caption
    {
        $copy = (new ChildListRewriter($this->unplaced(...)))->rewrite($caption);

        return $copy instanceof Caption ? $copy->withPos(null) : throw new LogicException('A caption rewrites to a caption');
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
        if (!method_exists($node, 'withPos')) {
            return $node;
        }
        $copy = $node->withPos(null);

        return $copy instanceof Node ? $copy : $node;
    }
}
