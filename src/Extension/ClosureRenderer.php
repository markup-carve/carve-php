<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Output\OutputNode;

/**
 * A host closure `(Ast\Node, RenderHost): OutputNode` as a renderer.
 *
 * @internal
 */
final readonly class ClosureRenderer implements NodeRenderer
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Extension\RenderHost):
     *     \MarkupCarve\Carve\Extension\Output\OutputNode $callback
     */
    public function __construct(private Closure $callback)
    {
    }

    public function render(Node $node, RenderHost $host): OutputNode
    {
        return ($this->callback)($node, $host);
    }
}
