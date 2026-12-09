<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * Where a refused claim's core node sits after the claims: its path, the tree that holds it, and the node there.
 *
 * @internal
 */
final readonly class RefusedClaimPlace
{
    /**
     * @param \MarkupCarve\Carve\Extension\RefusedClaim $claim
     * @param string|null $path
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param \MarkupCarve\Carve\Ast\Node $node The refused node or its stand-in in `$root`.
     */
    public function __construct(public RefusedClaim $claim, public ?string $path, public Node $root, public Node $node)
    {
    }
}
