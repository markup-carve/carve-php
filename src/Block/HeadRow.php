<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * One row of a pipe table in the head test (C2-B-178), which reads the span marks as C2-B-174 has it.
 *
 * @internal
 */
final class HeadRow
{
    /**
     * The width of each cell at its first column. Every other column of the cell is missing.
     *
     * @var array<int, int>
     */
    private array $widths = [];

    private bool $hasHeader = false;

    private bool $hasOther = false;

    /**
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cells
     * @param self|null $above The head row above.
     * @param int $columns The columns of the continuation rows: each one past the last cell forms a cell (C2-B-176).
     */
    public function __construct(array $cells = [], ?self $above = null, int $columns = 0)
    {
        $start = null;
        $column = 0;
        while (isset($cells[$column])) {
            $cell = $cells[$column];
            $this->hasHeader = $this->hasHeader || $cell->header;
            if ($cell->mark === '<' && $start !== null) {
                $this->widths[$start]++;
                $column++;

                continue;
            }
            $width = $above?->widthAt($cells, $column) ?? 0;
            if ($width > 0) {
                // The `^` and its run are part of the cell above, and a further `<` behind them joins nothing.
                $this->widths[$column] = $width;
                for ($end = $column + $width; $column < $end; $column++) {
                    $this->hasHeader = $this->hasHeader || $cells[$column]->header;
                }
                $start = null;

                continue;
            }
            $this->hasOther = $this->hasOther || !$cell->header;
            $this->widths[$column] = 1;
            $start = $column;
            $column++;
        }
        if ($column < $columns) {
            $this->hasOther = $this->hasOther || !$this->formsHeader($cells);
        }
        for (; $column < $columns; $column++) {
            $this->widths[$column] = 1;
        }
    }

    public function isHead(): bool
    {
        return $this->hasHeader && !$this->hasOther;
    }

    /**
     * Whether a cell that a continuation row adds to these cells is a header cell (C2-B-176).
     *
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cells
     */
    private function formsHeader(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (!$cell->header && $cell->mark !== '<') {
                return false;
            }
        }

        return true;
    }

    /**
     * The width of the cell that a `^` at the column joins, 0 when it joins none.
     *
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cells The row below.
     * @param int $column
     */
    private function widthAt(array $cells, int $column): int
    {
        $width = $this->widths[$column] ?? 0;
        if ($cells[$column]->mark !== '^') {
            return 0;
        }

        return $width <= 1 || TableCell::runBehind($cells, $column) === $width - 1 ? $width : 0;
    }
}
