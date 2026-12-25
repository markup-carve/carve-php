<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * The bytes that a content may be read beyond its passes: a fixed count and a number of times its length, so the cost
 * stays linear.
 *
 * @internal
 */
final class ReadBudget
{
    private readonly int $half;

    private int $left;

    public function __construct(int $free, int $times, int $length)
    {
        $this->left = $free + $times * $length;
        $this->half = intdiv($this->left, 2);
    }

    public function spend(int $bytes): void
    {
        $this->left -= $bytes;
    }

    public function isSpent(): bool
    {
        return $this->left <= 0;
    }

    public function isHalfSpent(): bool
    {
        return $this->left <= $this->half;
    }
}
