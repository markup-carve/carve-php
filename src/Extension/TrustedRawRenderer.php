<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Output\OutputNode;

/**
 * C2-X-086: a renderer registered with `trustedRaw`, whose `Raw` output nodes the host writes unchanged. Register only
 * a renderer whose raw HTML the host vouches for; `ExtensionDefinition` sets it with its `trustedRaw` argument.
 */
final readonly class TrustedRawRenderer implements NodeRenderer
{
    public NodeRenderer $renderer;

    /**
     * @param \MarkupCarve\Carve\Extension\NodeRenderer|\Closure $renderer A closure has the shape of `NodeRenderer::render()`.
     */
    public function __construct(NodeRenderer|Closure $renderer)
    {
        $this->renderer = $renderer instanceof Closure ? new ClosureRenderer($renderer) : $renderer;
    }

    public function render(Node $node, RenderHost $host): OutputNode
    {
        return $this->renderer->render($node, $host);
    }
}
