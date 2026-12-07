<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;

/**
 * A built-in renderer that still reads the engine node; the engine path calls it with its own node.
 *
 * @internal Goes when the built-in renderers read readonly nodes (#6658, stage X1).
 */
final readonly class EngineRenderer implements NodeRenderer
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Extension\RenderHost): string $engine
     */
    public function __construct(private Closure $engine)
    {
    }

    public function render(TypedNode $node, RenderHost $host): string
    {
        return $this->renderEngine(TypedTree::toInternal($node), $host);
    }

    public function renderEngine(Node $node, RenderHost $host): string
    {
        return ($this->engine)($node, $host);
    }
}
