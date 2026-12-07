<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

/**
 * A line and a column of C2-T-019: both 1-based, the column counted in code points.
 */
final readonly class SourcePosition
{
    public function __construct(public int $line, public int $column)
    {
    }
}
