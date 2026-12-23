<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * Where the lines of one content stand.
 *
 * @internal
 */
final readonly class ContentSpans
{
    /**
     * @param array<int> $lines The start and the end of each line behind the prefixes of its containers.
     * @param int $depth The containers around the content that count toward the depth cap (C2-B-190).
     */
    public function __construct(public array $lines, public int $depth = 0)
    {
    }
}
