<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use TypeError;

/**
 * A host closure `(Ast\Node, RenderHost): OutputNode` as a renderer.
 *
 * @internal
 */
final readonly class ClosureRenderer implements NodeRenderer
{
    /**
     * @param \Closure $callback `(Ast\Node, RenderHost): Output\OutputNode`.
     */
    public function __construct(private Closure $callback)
    {
    }

    public function render(Node $node, RenderHost $host): OutputNode
    {
        $output = ($this->callback)($node, $host);
        if (!$output instanceof OutputNode) {
            throw new TypeError('the renderer closure returned ' . get_debug_type($output) . ', not an Output\\OutputNode');
        }

        return $output;
    }
}
