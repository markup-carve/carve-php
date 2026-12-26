<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The letters of a slot, as of a title: from `$start` up to `$end`. A write can lose it with its text.
 *
 * @internal
 */
final class LiveSlot
{
    private ?int $start = null;

    private int $end = 0;

    public function enter(int $at): void
    {
        $this->start ??= $at;
    }

    public function leave(int $at): void
    {
        $this->end = $at;
    }

    public function start(): int
    {
        return $this->start ?? 0;
    }

    public function end(): int
    {
        return $this->end;
    }
}
