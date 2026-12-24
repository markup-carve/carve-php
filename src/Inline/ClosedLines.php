<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * The lines of a scan that no later bracket reaches back into. Where a comment takes the rest of such a line, the
 * entries its text closed stay open below everything that follows, so what follows reads as it did.
 *
 * @internal
 */
final class ClosedLines
{
    /**
     * In source order, with ascending depths.
     *
     * @var array<\MarkupCarve\Carve\Inline\ClosedLine>
     */
    private array $lines = [];

    /**
     * The `%%` kept so far, and those of them up to the last line end.
     */
    private int $kept = 0;

    private int $ended = 0;

    /**
     * On the open line, from its first kept `%%` on: the most open entries there, and the fewest brackets since.
     */
    private int $most = 0;

    private int $fewest = 0;

    /**
     * Whether a note closed there: where a comment takes that bracket, the caret pairs on later lines read in another way.
     */
    private bool $closesNote = false;

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    /**
     * A `%%` is kept inside that many open brackets and delimiters; returns its number.
     */
    public function keep(int $brackets, int $delimiters): int
    {
        $open = $brackets + $delimiters;
        if ($this->kept === $this->ended) {
            $this->most = $open;
            $this->fewest = $brackets;
            $this->closesNote = false;
        } else {
            $this->most = max($this->most, $open);
        }

        return $this->kept++;
    }

    /**
     * The line ends at an offset, in no atom.
     */
    public function end(int $end, int $brackets, int $delimiters): void
    {
        if ($this->kept === $this->ended) {
            return;
        }
        if (!$this->closesNote) {
            $this->lines[] = new ClosedLine(
                $end,
                $brackets,
                $this->ended,
                $this->kept,
                $this->most - $this->fewest,
                $brackets + $delimiters > $this->fewest,
            );
        }
        $this->ended = $this->kept;
    }

    /**
     * A closing bracket leaves that many brackets open, or -1 where none was.
     */
    public function close(int $depth): void
    {
        if ($this->kept === 0) {
            return;
        }
        $this->fewest = min($this->fewest, max($depth, 0));
        for ($last = count($this->lines) - 1; $last >= 0 && $this->lines[$last]->depth > $depth; $last--) {
            array_pop($this->lines);
        }
    }

    public function closeNote(): void
    {
        $this->closesNote = true;
    }

    public function forget(): void
    {
        $this->lines = [];
    }

    /**
     * The line that holds the `%%` with that number and ends at that offset, or null.
     */
    public function find(int $number, int $end): ?ClosedLine
    {
        $low = 0;
        $high = count($this->lines);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->lines[$middle]->to <= $number) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $line = $this->lines[$low] ?? null;

        return $line !== null && $line->from <= $number && $line->end === $end ? $line : null;
    }
}
