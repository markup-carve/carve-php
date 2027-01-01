<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

/**
 * The refused uses of a walk that reads the slots of an extension before its fallback. Both hold the same uses of the
 * source, so a use that the slots reported is not reported again in the fallback.
 *
 * @internal
 */
final class SlotRefusals
{
    private int $count = 0;

    private int $from = 0;

    /**
     * @var array<string, int>
     */
    private array $last = [];

    /**
     * The place of the walk before an extension, for `enterFallback()`.
     */
    public function place(): int
    {
        return $this->count;
    }

    public function enterFallback(int $place, bool $inFallback): void
    {
        $this->from = $inFallback ? $this->from : $place;
    }

    /**
     * Records a refused use and tells whether its extension reported it already. A use without a position never repeats.
     */
    public function repeats(int $start, int $end, string $message, bool $inFallback): bool
    {
        $key = $start . ':' . $end . ':' . $message;
        if ($start < 0) {
            return false;
        }
        if ($inFallback) {
            return ($this->last[$key] ?? -1) >= $this->from;
        }
        $this->last[$key] = $this->count++;

        return false;
    }
}
