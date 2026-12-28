<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * What an extension node of the typed claim pass came from: the claimed node, the extension and the claim.
 *
 * @internal
 */
final readonly class TypedClaimResult
{
    public function __construct(public Node $node, public string $name, public ClaimLink $link)
    {
    }
}
