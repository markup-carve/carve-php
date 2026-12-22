<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use function substr_count;

/**
 * Counts lines onward from the last offset asked for, so offsets in source order cost one pass over the source.
 *
 * @internal
 */
final class LineCounter
{
    private int $at = 0;

    private int $line;

    /**
     * @param string $source
     * @param int $linesAbove The lines of the file above the source, for a selection of an included file.
     */
    public function __construct(private readonly string $source, int $linesAbove = 0)
    {
        $this->line = $linesAbove + 1;
    }

    /**
     * The 1-based line of an offset of the source, counted in its file.
     */
    public function lineOf(int $offset): int
    {
        if ($offset >= $this->at) {
            $this->line += substr_count($this->source, "\n", $this->at, $offset - $this->at);
        } else {
            $this->line -= substr_count($this->source, "\n", $offset, $this->at - $offset);
        }
        $this->at = $offset;

        return $this->line;
    }
}
