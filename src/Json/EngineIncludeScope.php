<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\View\IncludeScope;

/**
 * The include chain of a readonly node read from an engine view, which the engine nodes still hold.
 *
 * @internal Goes with the engine bridge for document transforms (#6658, stage C1b).
 */
final readonly class EngineIncludeScope implements IncludeScope
{
    public function __construct(private TypedNodeMap $map)
    {
    }

    public function chain(Node $node): array
    {
        return array_values($this->map->engineNode($node)->includeChain);
    }
}
