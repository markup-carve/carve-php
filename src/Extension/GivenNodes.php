<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * The nodes a claim gave to its transform.
 *
 * @internal
 */
interface GivenNodes
{
    /**
     * Whether a node is one of the claimed node or of its view.
     */
    public function holds(Node $node): bool;
}
