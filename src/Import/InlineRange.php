<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Inclusive document-order interval occupied by an inline carrier.
 *
 * @internal
 */
final readonly class InlineRange
{
    public function __construct(public int $first, public int $last)
    {
    }
}
