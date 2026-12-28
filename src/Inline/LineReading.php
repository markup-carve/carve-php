<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * C2-I-074: the line starts of a scan, each with how far down the rest closes the brackets that are open there. A later
 * scan that has the same entries there down to that depth reads the rest alike, so it knows which of its open images form.
 *
 * @internal
 */
final class LineReading
{
    /**
     * The line starts so far, with ascending offsets.
     *
     * @var array<\MarkupCarve\Carve\Inline\LineStart>
     */
    private array $starts = [];

    /**
     * The runs of line starts behind which the rest closes the brackets down to the same depth, or to -1 where it closes
     * one more than are open: the number of the first start of each, and that depth, in ascending order.
     *
     * @var array<int>
     */
    private array $firsts = [];

    /**
     * @var array<int>
     */
    private array $lowest = [];

    /**
     * The most entries that were open where the scan read an opener.
     */
    private int $peak = 0;

    /**
     * Per image that formed, in the order of their ends: its end, and the first opener of it and of those behind it.
     *
     * @var array<int>
     */
    private array $ends = [];

    /**
     * @var array<int>
     */
    private array $openers = [];

    /**
     * Where the scan ended, and whether that is the end of the content.
     */
    public int $end = 0;

    private bool $whole = false;

    /**
     * The last `%%` settled since the scan, or -1. What stands in front of it may read in another way now.
     */
    public int $settled = -1;

    public function start(LineStart $line): void
    {
        $this->firsts[] = count($this->starts);
        $this->lowest[] = $line->brackets;
        $this->starts[] = $line;
    }

    /**
     * A closing bracket leaves that many brackets open, or -1 where none was.
     */
    public function close(int $depth): void
    {
        $first = -1;
        for ($last = count($this->lowest) - 1; $last >= 0 && $this->lowest[$last] > $depth; $last--) {
            array_pop($this->lowest);
            $first = array_pop($this->firsts) ?? -1;
        }
        if ($first >= 0) {
            $this->firsts[] = $first;
            $this->lowest[] = $depth;
        }
    }

    /**
     * The scan ended at an offset, with the content or not.
     *
     * @param int $end
     * @param bool $whole
     * @param int $peak
     * @param array<int, int> $formed The end of each image, by its opener, in the order of the ends.
     */
    public function finish(int $end, bool $whole, int $peak, array $formed): void
    {
        $this->end = $end;
        $this->whole = $whole;
        $this->settled = -1;
        $this->peak = $peak;
        $this->ends = array_values($formed);
        $this->openers = array_keys($formed);
        for ($at = count($this->openers) - 2; $at >= 0; $at--) {
            $this->openers[$at] = min($this->openers[$at], $this->openers[$at + 1]);
        }
    }

    /**
     * The offset of the first image opener in front of a line that forms an image behind it, or the largest number for
     * none. Null where the scan does not tell: the entries that the rest closes are others, there is other room
     * (C2-I-118), or the scan ended before each of those images closed.
     */
    public function formsFrom(LineStart $line): ?int
    {
        $number = $this->firstFrom($this->starts, static fn (LineStart $start): bool => $start->at >= $line->at);
        $known = $this->starts[$number] ?? null;
        if ($known?->at !== $line->at || $line->at <= $this->settled || !$this->hasSameRoom($known, $line->room)) {
            return null;
        }
        $low = $this->lowest[$this->firstFrom($this->firsts, static fn (int $first): bool => $first > $number) - 1] ?? -1;
        $closed = $known->brackets - $low;
        if (
            (!$this->whole && $line->brackets - $closed > $line->stack->belowImages)
            || ($low < 0 && $known->brackets !== $line->brackets)
        ) {
            return null;
        }
        if (!$line->stack->isAlike($known->stack, $closed, $low < 0)) {
            return null;
        }
        $opener = $this->openers[$this->firstFrom($this->ends, static fn (int $end): bool => $end >= $line->at)] ?? PHP_INT_MAX;

        return $opener < $line->at ? $opener : PHP_INT_MAX;
    }

    /**
     * As much room as the scan had, or enough for all that it opened where it found room for every opener.
     */
    private function hasSameRoom(LineStart $known, int $room): bool
    {
        return $room === $known->room
            || ($this->peak < Tables::INLINE_DEPTH && $this->peak - (Tables::INLINE_DEPTH - $known->room) < $room);
    }

    /**
     * The number of the first entry that a test holds for, as it does for each one behind it, or the count.
     *
     * @template T
     *
     * @param array<T> $entries
     * @param callable(T): bool $holds
     */
    private function firstFrom(array $entries, callable $holds): int
    {
        $low = 0;
        $high = count($entries);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($holds($entries[$middle])) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }

        return $low;
    }
}
