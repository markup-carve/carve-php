<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Node;

/**
 * The claim site of the typed claim pass: the claimed node is readonly already.
 *
 * @internal
 */
final readonly class TypedClaimSite implements ClaimSite
{
    public function __construct(private Node $claimed, private TypedClaims $pass)
    {
    }

    public function node(): Node
    {
        return $this->claimed;
    }

    public function divName(Node $div): ?string
    {
        return $div instanceof Div ? $this->pass->divName($div) : null;
    }

    /**
     * @throws \MarkupCarve\Carve\Extension\TypedClaimFallback
     *
     * @return array<string, string>
     */
    public function divSource(Node $div, string $name): array
    {
        return $div instanceof Div ? $this->pass->divSource($div, $name) : throw new TypedClaimFallback();
    }
}
