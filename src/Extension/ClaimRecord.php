<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * One transform call of the typed claim pass: the claim it got and what it returned.
 *
 * @internal
 */
final readonly class ClaimRecord
{
    public function __construct(public ClaimTransform $transform, public Claim $claim, public ?Node $result)
    {
    }

    /**
     * Whether the engine pass offers the same transform the same claim.
     */
    public function matches(ClaimTransform $transform, Claim $claim): bool
    {
        return $transform === $this->transform && $claim->form === $this->claim->form && $claim->name === $this->claim->name
            && $claim->source === $this->claim->source;
    }
}
