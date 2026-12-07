<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;

/**
 * A host closure `(Ast\Node, RenderHost): string` as a renderer.
 *
 * @internal
 */
final readonly class ClosureRenderer implements NodeRenderer
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Extension\RenderHost): string $callback
     */
    public function __construct(private Closure $callback)
    {
    }

    public function render(Node $node, RenderHost $host): string
    {
        return ($this->callback)($node, $host);
    }
}
