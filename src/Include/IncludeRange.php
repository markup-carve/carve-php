<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * The UTF-8 byte range of an include directive in its including file (C2-N-083).
 */
final readonly class IncludeRange
{
    public function __construct(public int $startOffset, public int $endOffset)
    {
    }
}
