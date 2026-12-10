<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Export\ExportHost;

/**
 * A host closure `(Ast\Node, ExportHost): string` as an exporter.
 *
 * @internal
 */
final readonly class ClosureExporter implements NodeExporter
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Export\ExportHost): string $callback
     */
    public function __construct(private Closure $callback)
    {
    }

    public function export(Node $node, ExportHost $host): string
    {
        return ($this->callback)($node, $host);
    }
}
