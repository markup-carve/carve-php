<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Output\OutputNode;

/**
 * C2-X-033, C2-X-034: renders a registered extension node as structured output, which the host checks (C2-X-084) and
 * writes (C2-X-085). A throw or output that fails the check writes the fallback (C2-X-050).
 */
interface NodeRenderer
{
    public function render(Node $node, RenderHost $host): OutputNode;
}
