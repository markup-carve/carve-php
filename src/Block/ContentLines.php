<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use function count;

/**
 * Where the block pass read the lines of each paragraph, heading, caption and term of a source with comments, which the
 * source alone does not tell. Lint reads the content of a comment again with it (C2-I-077).
 *
 * @internal
 */
final class ContentLines
{
    /**
     * The start and the end of each line of a content behind the prefixes of its containers, in source order. A content of
     * one line is left out.
     *
     * @var list<array<int>>
     */
    private array $contents = [];

    /**
     * @var array<int, true>
     */
    private array $labelEnds = [];

    /**
     * @param array<int> $spans
     */
    public function add(array $spans): void
    {
        if (count($spans) > 2) {
            $this->contents[] = $spans;
        }
    }

    /**
     * Notes a comment-only line that would, as text, end the open heading, caption or term (C2-B-234).
     */
    public function endLabel(int $comment): void
    {
        $this->labelEnds[$comment] = true;
    }

    public function endsLabel(int $comment): bool
    {
        return isset($this->labelEnds[$comment]);
    }

    /**
     * The lines of the content of several lines that holds a byte, or null.
     *
     * @return array<int>|null
     */
    public function around(int $offset): ?array
    {
        $low = 0;
        $high = count($this->contents);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->contents[$middle][0] <= $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $spans = $this->contents[$low - 1] ?? null;

        return $spans !== null && $offset < $spans[count($spans) - 1] ? $spans : null;
    }
}
