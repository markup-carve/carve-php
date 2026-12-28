<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use function count;
use function max;
use function sort;

/**
 * The columns that row spans take from the rows below them, as ranges: an entry per column would grow with the counts
 * of the tree instead of its cells. A row asks for and takes columns from left to right.
 *
 * @internal
 */
final class TakenColumns
{
    /**
     * Ranges of the rows above by first column; they can overlap.
     *
     * @var list<array{int, int, int}> The first column, the column behind the range and the last row it covers.
     */
    private array $ranges = [];

    /**
     * @var list<array{int, int, int}> The ranges the current row adds.
     */
    private array $added = [];

    private int $at = 0;

    private int $until = 0;

    public function startRow(int $row): void
    {
        $this->at = 0;
        $this->until = 0;
        if ($this->added === []) {
            return;
        }
        sort($this->added);
        $old = $this->ranges;
        $this->ranges = [];
        $i = 0;
        foreach ($this->added as $range) {
            for (; isset($old[$i]) && $old[$i][0] <= $range[0]; $i++) {
                $this->keep($old[$i], $row);
            }
            $this->keep($range, $row);
        }
        for (; isset($old[$i]); $i++) {
            $this->keep($old[$i], $row);
        }
        $this->added = [];
    }

    /**
     * The first column from `$column` that no span takes in the row.
     */
    public function free(int $column, int $row): int
    {
        $column = max($column, $this->until);
        for (; isset($this->ranges[$this->at]) && $this->ranges[$this->at][0] <= $column; $this->at++) {
            [, $end, $last] = $this->ranges[$this->at];
            if ($last >= $row) {
                $column = max($column, $end);
            }
        }

        return $column;
    }

    /**
     * The column behind the last one that a span from above takes in the row.
     */
    public function end(int $row): int
    {
        $end = 0;
        foreach ($this->ranges as [, $behind, $last]) {
            $end = $last >= $row ? max($end, $behind) : $end;
        }

        return $end;
    }

    public function take(int $column, int $width, int $lastRow): void
    {
        $this->added[] = [$column, $column + $width, $lastRow];
        $this->until = max($this->until, $column + $width);
    }

    /**
     * @param array{int, int, int} $range
     * @param int $row
     */
    private function keep(array $range, int $row): void
    {
        if ($range[2] < $row) {
            return;
        }
        $last = count($this->ranges) - 1;
        if ($last >= 0 && $this->ranges[$last][1] === $range[0] && $this->ranges[$last][2] === $range[2]) {
            $this->ranges[$last][1] = $range[1];
        } else {
            $this->ranges[] = $range;
        }
    }
}
