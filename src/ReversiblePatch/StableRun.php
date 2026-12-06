<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * The longest run of pairings whose earlier indexes increase, found with a Fenwick tree over the earlier index; among
 * equally long runs, the one with more siblings at their old index wins.
 *
 * @internal
 */
final class StableRun
{
    /**
     * Per Fenwick slot: run length, fixed count, last pairing.
     *
     * @var array<int, array{int, int, int}>
     */
    private array $best;

    /**
     * @var array<int, int>
     */
    private array $previous = [];

    /**
     * @var array{int, int, int}
     */
    private array $overall = [0, 0, -1];

    public function __construct(private readonly int $width)
    {
        $this->best = array_fill(0, $width, [0, 0, -1]);
    }

    public function add(int $index, int $old, bool $fixed): void
    {
        $prior = [0, 0, -1];
        for ($at = $old; $at > 0; $at -= $at & -$at) {
            if (self::better($this->best[$at], $prior)) {
                $prior = $this->best[$at];
            }
        }
        $current = [$prior[0] + 1, $prior[1] + (int)$fixed, $index];
        $this->previous[$index] = $prior[2];
        for ($at = $old + 1; $at < $this->width; $at += $at & -$at) {
            if (self::better($current, $this->best[$at])) {
                $this->best[$at] = $current;
            }
        }
        if (self::better($current, $this->overall)) {
            $this->overall = $current;
        }
    }

    /**
     * @return array<int, true> The pairing indexes of the run.
     */
    public function members(): array
    {
        $stable = [];
        for ($index = $this->overall[2]; $index >= 0; $index = $this->previous[$index]) {
            $stable[$index] = true;
        }

        return $stable;
    }

    /**
     * @param array{int, int, int} $left
     * @param array{int, int, int} $right
     */
    private static function better(array $left, array $right): bool
    {
        return $left[0] > $right[0] || ($left[0] === $right[0] && $left[1] > $right[1]);
    }
}
