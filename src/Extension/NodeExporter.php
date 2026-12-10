<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Export\ExportHost;

/**
 * C2-X-036: writes a registered extension node for one built-in export target (`markdown`, `plain` or `ansi`). The
 * output is trusted host text; `ExportHost::fallback()` gives the core output of the node.
 */
interface NodeExporter
{
    public function export(Node $node, ExportHost $host): string;
}
