<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * The 1-based first and last line of a selected include region (C2-N-037 to C2-N-041).
 */
final readonly class IncludeRegion
{
    public function __construct(public int $start, public int $end)
    {
    }
}
