<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Output\OutputNode;

/**
 * Calls a renderer with the services of the running engine, if it takes them.
 *
 * @internal
 */
final readonly class BoundRenderer implements NodeRenderer
{
    public function __construct(private NodeRenderer $renderer, private HostServices $services)
    {
    }

    public function render(Node $node, RenderHost $host): OutputNode
    {
        $renderer = $this->renderer instanceof TrustedRawRenderer ? $this->renderer->renderer : $this->renderer;
        if ($renderer instanceof NeedsHostServices) {
            $renderer = $renderer->withServices($this->services);
        }

        return $renderer->render($node, $host);
    }
}
