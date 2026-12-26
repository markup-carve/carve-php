<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The letters and the marks of a slot, as of a title: from `$start` up to `$end`, and from `$first` up to `$last`. A write
 * can lose it with its text.
 *
 * @internal
 */
final class LiveSlot
{
    private int $start = -1;

    private int $end = -1;

    private int $first = 0;

    private int $last = 0;

    /**
     * @param bool $isReported Whether the write names a loss at the slot or around it. Only such a slot can be lost.
     */
    public function __construct(public readonly bool $isReported)
    {
    }

    public function enter(int $letters, int $marks): void
    {
        if ($this->start < 0) {
            $this->start = $letters;
            $this->first = $marks;
        }
    }

    public function leave(int $letters, int $marks): void
    {
        $this->end = $letters;
        $this->last = $marks;
    }

    public function start(): int
    {
        return $this->start;
    }

    public function end(): int
    {
        return $this->end;
    }

    public function first(): int
    {
        return $this->first;
    }

    public function last(): int
    {
        return $this->last;
    }
}
