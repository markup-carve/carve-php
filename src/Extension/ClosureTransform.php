<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;

/**
 * A host closure `(Claim): ?Ast\Node` as a transform.
 *
 * @internal
 */
final readonly class ClosureTransform implements ClaimTransform
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Extension\Claim): (\MarkupCarve\Carve\Ast\Node|null) $callback
     */
    public function __construct(private Closure $callback)
    {
    }

    public function transform(Claim $claim): ?Node
    {
        return ($this->callback)($claim);
    }
}
