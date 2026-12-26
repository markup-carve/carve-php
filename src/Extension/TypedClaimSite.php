<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;

/**
 * The claim site of the typed claim pass: the claimed node is readonly already, and handed over unresolved.
 *
 * @internal
 */
final readonly class TypedClaimSite implements ClaimSite, GivenNodes
{
    public function __construct(private UnresolvedClaim $claimed, private TypedClaims $pass)
    {
    }

    public function node(): Node
    {
        return $this->claimed->view;
    }

    public function divName(Node $div): ?string
    {
        $div = $this->claimed->original($div);

        return $div instanceof Div ? $this->pass->divName($div) : null;
    }

    public function divSource(Node $div, string $name): BlockExtensionSource
    {
        return $this->pass->divSource($this->claimed->original($div), $name);
    }

    public function holds(Node $node): bool
    {
        return $this->claimed->holds($node);
    }
}
