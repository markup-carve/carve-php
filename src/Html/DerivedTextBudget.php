<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Node;

/**
 * C2-H-201: the derived-text bytes one render may write, and whether the first overrun was reported.
 *
 * @internal
 */
final class DerivedTextBudget
{
    public function __construct(
        public readonly int $budget,
        public int $remaining,
        public bool $reported = false,
    ) {
    }

    /**
     * Draws `$cost` bytes, or reports the first overrun, on `$at` when given, and returns false.
     */
    public function fits(int $cost, RenderLog $log, ?Node $at = null): bool
    {
        if ($cost <= $this->remaining) {
            $this->remaining -= $cost;

            return true;
        }
        if (!$this->reported) {
            $this->reported = true;
            $log->loss('derived-text-budget', 'warning', ['budget' => $this->budget], node: $at);
        }

        return false;
    }
}
