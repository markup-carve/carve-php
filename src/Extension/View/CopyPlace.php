<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Extension\IndexTerms;

/**
 * Whether a copied extension without visible content leaves an empty span (C2-N-091).
 *
 * @internal
 */
final readonly class CopyPlace
{
    /**
     * One that was written empty does. One whose fallback drops its content does not, nor does an index marker, which is
     * invisible (C2-H-143).
     */
    public function isKept(string $name, string $body): bool
    {
        return $body === '' && $name !== IndexTerms::MARKER;
    }
}
