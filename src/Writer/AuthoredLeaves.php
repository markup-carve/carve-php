<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * The leaf blocks of an authored source by byte span. A group written alone counts its paths from its own first block,
 * while its layout keeps the offsets of the whole source.
 *
 * @internal
 */
final readonly class AuthoredLeaves
{
    /**
     * @param array<int, array{int, int, \MarkupCarve\Carve\Ast\Node}> $leaves The inline range of each leaf and the
     *   leaf, by start.
     */
    public function __construct(private array $leaves)
    {
    }

    /**
     * The leaf whose inline content stands in the block from `$start` to `$end`.
     */
    public function within(int $start, int $end): ?Node
    {
        $low = 0;
        $high = count($this->leaves);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->leaves[$middle][0] < $start) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $found = $this->leaves[$low] ?? null;

        return $found !== null && $found[1] <= $end ? $found[2] : null;
    }
}
