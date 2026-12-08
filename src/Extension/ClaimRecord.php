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
}
