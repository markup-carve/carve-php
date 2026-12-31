<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * Text that no fix may touch.
 *
 * @internal
 */
final class FixKeptText
{
    /**
     * Disjoint, in source order.
     *
     * @var list<\MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private readonly array $regions;

    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\ByteRange> $regions
     */
    public function __construct(array $regions = [])
    {
        usort($regions, static fn (ByteRange $a, ByteRange $b): int => $a->startOffset <=> $b->startOffset);
        $merged = [];
        foreach ($regions as $next) {
            $last = end($merged);
            if ($last !== false && $next->startOffset < $last->endOffset) {
                array_pop($merged);
                $next = new ByteRange($last->startOffset, max($last->endOffset, $next->endOffset));
            }
            $merged[] = $next;
        }
        $this->regions = $merged;
    }

    public function isEmpty(): bool
    {
        return $this->regions === [];
    }

    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\ByteRange> $regions
     */
    public function with(array $regions): self
    {
        return $regions === [] ? $this : new self([...$this->regions, ...$regions]);
    }

    /**
     * The fix of a finding starts or ends in a region. That of a bullet is its marker, though the finding holds the whole item.
     */
    public function meets(string $rule, ByteRange $range): bool
    {
        $end = $rule === 'djot-plus-bullet' ? $range->startOffset + 1 : $range->endOffset;

        return $this->holds($range->startOffset) || ($end > $range->startOffset && $this->holds($end - 1));
    }

    /**
     * The regions after a pass, or null where the pass rewrote a block around one.
     */
    public function moved(FixMap $pass): ?self
    {
        $regions = [];
        foreach ($this->regions as $region) {
            $next = $pass->region($region);
            if ($next === null) {
                return null;
            }
            $regions[] = $next;
        }

        return new self($regions);
    }

    private function holds(int $offset): bool
    {
        $low = 0;
        $high = count($this->regions);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->regions[$middle]->startOffset <= $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low > 0 && $this->regions[$low - 1]->endOffset > $offset;
    }
}
