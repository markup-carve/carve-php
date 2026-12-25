<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Snippet\Expander;

/**
 * Expander::admits() for a readonly expansion: the node limit and the derived-text budget of the render (C2-N-094,
 * C2-H-201).
 *
 * @internal
 */
final class TypedSnippetBudget
{
    /**
     * The nodes and bytes of a copy of each definition, by name.
     *
     * @var array<string, array{int, int}>
     */
    public array $costs = [];

    private int $total = 0;

    private int $left;

    public function __construct(private int $limit, private int $budget)
    {
        $this->left = $budget;
    }

    /**
     * Whether a definition copied before, with a wrapper of `$nodes` and `$bytes`, cannot fit: the caller then makes no
     * copy, whose nodes would stay in memory.
     */
    public function refuses(string $name, int $nodes, int $bytes): bool
    {
        $cost = $this->costs[$name] ?? null;

        return $cost !== null && !$this->fits($cost[0] + $nodes, $cost[1] + $bytes);
    }

    /**
     * Charges a copy that fits.
     */
    public function admits(int $count, int $bytes): bool
    {
        if (!$this->fits($count, $bytes)) {
            return false;
        }
        $this->total += $count;
        $this->left -= Expander::NODE_COST * $count + $bytes;

        return true;
    }

    public function isHalfLeft(): bool
    {
        return $this->total * 2 <= $this->limit && $this->left * 2 >= $this->budget;
    }

    private function fits(int $count, int $bytes): bool
    {
        return $this->total + $count <= $this->limit && Expander::NODE_COST * $count + $bytes <= $this->left;
    }
}
