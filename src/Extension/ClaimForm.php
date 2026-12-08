<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-005 to C2-X-010: the core form a matcher claims.
 */
enum ClaimForm: string
{
    case Div = 'div';
    case Fence = 'fence';
    case Inline = 'inline';
    case Leaf = 'leaf';
}
