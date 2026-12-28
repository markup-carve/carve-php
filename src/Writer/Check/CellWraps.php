<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Where the recorded continuation rows break a table cell (C2-L-020), by the path of each node.
 *
 * @internal
 */
final readonly class CellWraps
{
    /**
     * @param array<string, list<int>> $points The byte offsets in each node; one that is no text starts a fragment.
     * @param list<int> $lines The line of each fragment behind the first, in content order.
     */
    public function __construct(public array $points = [], public array $lines = [])
    {
    }
}
