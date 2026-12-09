<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;

/**
 * Where a refused claim's core node sits after the claims: its path, the tree that holds it, and how to find it there.
 *
 * @internal
 */
final readonly class RefusedClaimPlace
{
    /**
     * @param \MarkupCarve\Carve\Extension\RefusedClaim $claim
     * @param string|null $path
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $match
     */
    public function __construct(public RefusedClaim $claim, public ?string $path, public Node $root, public Closure $match)
    {
    }
}
