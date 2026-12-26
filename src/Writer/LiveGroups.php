<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Where each group of `$size` letters of the left text, which is UTF-32, of a gap stands.
 *
 * @internal
 */
final class LiveGroups
{
    /**
     * @var array<int|string, int>
     */
    private array $heads = [];

    /**
     * @var array<int, int> The next place of the group at each place that has one.
     */
    private array $nexts = [];

    public function __construct(string $left, LiveGap $gap, private readonly int $size)
    {
        for ($at = $gap->to - $size; $at >= $gap->from; $at--) {
            $group = substr($left, 4 * $at, 4 * $size);
            if (isset($this->heads[$group])) {
                $this->nexts[$at] = $this->heads[$group];
            }
            $this->heads[$group] = $at;
        }
    }

    /**
     * The first rest of `$gap` where both texts go on with one group, with the fewest letters passed, or its end.
     */
    public function nearest(string $right, LiveGap $gap): LiveGap
    {
        $best = $gap->behind($gap->to, $gap->end);
        $passed = PHP_INT_MAX;
        for ($place = $gap->start; $place + $this->size <= $gap->end && $place - $gap->start < $passed; $place++) {
            $at = $this->next(substr($right, 4 * $place, 4 * $this->size), $gap->from);
            if ($at !== null && $at - $gap->from + $place - $gap->start < $passed) {
                $best = $gap->behind($at, $place);
                $passed = $at - $gap->from + $place - $gap->start;
            }
        }

        return $best;
    }

    /**
     * The first place of `$group` at or behind `$at`. `$at` only grows, so each place is passed once.
     */
    private function next(string $group, int $at): ?int
    {
        $head = $this->heads[$group] ?? null;
        if ($head === null || $head >= $at) {
            return $head;
        }
        while ($head !== null && $head < $at) {
            $head = $this->nexts[$head] ?? null;
        }
        if ($head === null) {
            unset($this->heads[$group]);
        } else {
            $this->heads[$group] = $head;
        }

        return $head;
    }
}
