<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * A claim whose transform gave no valid extension node: the core node stays, and the parse reports it (C2-X-050).
 *
 * @internal
 */
final readonly class RefusedClaim
{
    public function __construct(public Node $node, public string $name)
    {
    }
}
