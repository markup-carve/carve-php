<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * C2-X-005 to C2-X-016: turns the core node a matcher claims into an extension node, or declines with null.
 */
interface ClaimTransform
{
    public function transform(Claim $claim): ?Node;
}
