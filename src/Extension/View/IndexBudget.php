<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * The bytes an index may still write; spending past zero ends the index.
 *
 * @internal
 */
final class IndexBudget
{
    public function __construct(private int $left)
    {
    }

    /**
     * Spends `$bytes`; false when the budget is spent by it.
     */
    public function spend(int $bytes): bool
    {
        $this->left -= $bytes;

        return $this->left >= 0;
    }

    public function spent(): bool
    {
        return $this->left < 0;
    }
}
