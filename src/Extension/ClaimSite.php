<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;

/**
 * Where a claim reads the claimed node and the divs inside it; the claim pass that offers the node provides it.
 *
 * @internal
 */
interface ClaimSite
{
    public function node(): TypedNode;

    /**
     * The source name of a div inside the claimed node, or null for one written without a name.
     */
    public function divName(TypedNode $div): ?string;

    /**
     * C2-X-024: the source record of a div inside the claimed node.
     */
    public function divSource(TypedNode $div, string $name): BlockExtensionSource;
}
