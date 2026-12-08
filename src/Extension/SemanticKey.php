<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-066: a span key an extension gives a rendering meaning, with the attribute its value maps to.
 */
final readonly class SemanticKey
{
    /**
     * @param string $key Lowercase, as `samp` or `q`.
     * @param string|null $attribute The attribute that takes the key's value, as `title` for `abbr`.
     */
    public function __construct(public string $key, public ?string $attribute = null)
    {
    }
}
