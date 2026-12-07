<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * C2-X-033, C2-X-034: writes the HTML of a registered extension node. The output is trusted host HTML.
 */
interface NodeRenderer
{
    public function render(Node $node, RenderHost $host): string;
}
