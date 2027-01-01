<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * The column each head cell starts in, placed as the resolver places them (C2-A-093, C2-B-174): past the slots spans
 * above and before it cover; with span marks in the tree a count takes its slots only where no mark spells it.
 *
 * @internal
 */
final class TableHeadGrid
{
    /**
     * @var int
     */
    private const MAX_SPAN = 1000;

    /**
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node\TableRow, 1: bool}> Each row and whether it is in the head.
     */
    private array $rows = [];

    private bool $marks = false;

    /**
     * @var array<int, array<int, true>>
     */
    private array $taken = [];

    /**
     * Row spans waiting at a column: their row, rows and columns.
     *
     * @var array<int, array{0: int, 1: int, 2: int}>
     */
    private array $pending = [];

    /**
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node\TableCell, 1: int}>
     */
    private array $head = [];

    public function __construct(Table $table)
    {
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            foreach ($group->children as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $this->rows[] = [$row, $group instanceof TableHead];
                foreach ($row->children as $cell) {
                    $this->marks = $this->marks || ($cell instanceof TableCell && $cell->span !== null);
                }
            }
        }
        $limit = count($this->rows);
        while (!$this->marks && $limit > 0 && !$this->rows[$limit - 1][1]) {
            $limit--;
        }
        for ($r = 0; $r < $limit; $r++) {
            $this->placeRow($r);
        }
    }

    /**
     * The head cells in order, each with its column.
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node\TableCell, 1: int}>
     */
    public function headCells(): array
    {
        return $this->head;
    }

    private function placeRow(int $r): void
    {
        [$row, $inHead] = $this->rows[$r];
        $cells = array_filter($row->children, static fn (object $cell): bool => $cell instanceof TableCell);
        $c = 0;
        foreach ($cells as $at => $cell) {
            while (isset($this->taken[$r][$c])) {
                $c++;
            }
            if ($this->pending !== []) {
                $c = $this->nextFree($r, $c, $cells, $at);
            }
            if ($inHead) {
                $this->head[] = [$cell, $c];
            }
            if ($cell->colspan === null && $cell->rowspan === null) {
                $this->taken[$r][$c++] = true;

                continue;
            }
            [$rows, $cols, $width] = $this->slots($cells, $at);
            if ($this->marks && $rows > 1) {
                $this->pending[$c] = [$r, $rows, $width];
                $rows = 1;
            }
            $this->take($r, $r + $rows, $c, 0, $cols);
            $c += $cols;
        }
        foreach ($this->pending as $at => $held) {
            if ($held[0] < $r) {
                unset($this->pending[$at]);
                $this->take($r, $held[0] + $held[1], $at, 0, $held[2]);
            }
        }
    }

    private function take(int $fromRow, int $toRow, int $column, int $fromColumn, int $toColumn): void
    {
        for ($i = $fromRow; $i < $toRow; $i++) {
            for ($j = $fromColumn; $j < $toColumn; $j++) {
                $this->taken[$i][$column + $j] = true;
            }
        }
    }

    /**
     * The first free column from `$c`; a row span waiting there is spelled by a `^` that reaches it, otherwise it
     * takes its slots.
     *
     * @param int $r
     * @param int $c
     * @param array<\MarkupCarve\Carve\Ast\Node\TableCell> $cells
     * @param int $at
     */
    private function nextFree(int $r, int $c, array $cells, int $at): int
    {
        while (true) {
            while (isset($this->taken[$r][$c])) {
                $c++;
            }
            $held = $this->pending[$c] ?? null;
            if ($held === null || $held[0] >= $r) {
                return $c;
            }
            unset($this->pending[$c]);
            if ($cells[$at]->span === TableCellSpan::Rowspan) {
                // C2-B-172: the run of `<` cells behind the `^` holds the other columns itself.
                if ($this->runBehind($cells, $at) !== $held[2] - 1) {
                    $this->take($r, $held[0] + $held[1], $c, 1, $held[2]);
                }

                return $c;
            }
            $this->take($r, $held[0] + $held[1], $c, 0, $held[2]);
        }
    }

    /**
     * The rows and columns a cell takes before its row span is decided, and the columns it spans.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node\TableCell> $cells
     * @param int $at
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function slots(array $cells, int $at): array
    {
        $cell = $cells[$at];
        $cols = $this->count($cell->colspan);
        $rows = $this->count($cell->rowspan);
        if (!$this->marks) {
            return [$rows, $cols, $cols];
        }
        if ($cell->span !== null) {
            return [1, 1, 1];
        }
        $marked = $this->runBehind($cells, $at);
        if ($marked > 0 || $cols === 1) {
            return [$rows, 1, $marked + 1];
        }

        return [$rows, $cols, $cols];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node\TableCell> $cells
     * @param int $at
     */
    private function runBehind(array $cells, int $at): int
    {
        $run = 0;
        while (($cells[$at + $run + 1] ?? null)?->span === TableCellSpan::Colspan) {
            $run++;
        }

        return $run;
    }

    private function count(?int $value): int
    {
        return $value !== null && $value > 1 ? min($value, self::MAX_SPAN) : 1;
    }
}
