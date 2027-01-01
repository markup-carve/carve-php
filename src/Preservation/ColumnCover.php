<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

/**
 * Per column, how many more rows of the group a row span from above still covers.
 *
 * @internal
 */
final class ColumnCover
{
    /**
     * @var array<int, int>
     */
    private array $rows = [];

    /**
     * The first column of the cell that last covered each column.
     *
     * @var array<int, int>
     */
    private array $starts = [];

    /**
     * The first column from `$column` on that no span covers; each covered column passed gives up one row.
     */
    public function nextFree(int $column): int
    {
        while (($this->rows[$column] ?? 0) > 0) {
            $this->rows[$column]--;
            $column++;
        }

        return $column;
    }

    public function covers(int $column): bool
    {
        return ($this->rows[$column] ?? 0) > 0;
    }

    /**
     * Whether one cell from above covers the column and the one before it.
     */
    public function continues(int $column): bool
    {
        return $this->covers($column) && ($this->starts[$column] ?? $column) < $column;
    }

    public function release(int $column): void
    {
        $this->rows[$column] = ($this->rows[$column] ?? 0) - 1;
    }

    /**
     * A cell from `$column` over `$width` columns covers `$rows` more rows below.
     */
    public function cover(int $column, int $width, int $rows): void
    {
        for ($at = $column; $at < $column + $width; $at++) {
            $this->rows[$at] = $rows;
            $this->starts[$at] = $column;
        }
    }
}
