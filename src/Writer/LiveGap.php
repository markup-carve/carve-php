<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Part of two texts: `$from` up to `$to` in the left one, `$start` up to `$end` in the right one.
 *
 * @internal
 */
final readonly class LiveGap
{
    public function __construct(public int $from, public int $to, public int $start, public int $end)
    {
    }

    public function isOpen(): bool
    {
        return $this->from < $this->to && $this->start < $this->end;
    }

    public function behind(int $from, int $start): self
    {
        return new self($from, $this->to, $start, $this->end);
    }

    public function before(self $rest): self
    {
        return new self($this->from, $rest->from, $this->start, $rest->start);
    }
}
