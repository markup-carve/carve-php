<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;

/**
 * The cell grid of a readonly table, as `TableGrid::expand()` gives it for an engine table: with span marks in the tree
 * (C2-B-172) every cell, a mark cell included, holds one slot; without them the counts place the cells.
 *
 * @internal
 */
final class TypedTableGrid
{
    /**
     * Rows in order, each with its group.
     *
     * @var array<int, array{0: \MarkupCarve\Carve\Ast\Generated\TableRow, 1: \MarkupCarve\Carve\Ast\Node}>
     */
    private array $rows = [];

    /**
     * Starting column per cell, by object id.
     *
     * @var array<int, int>
     */
    private array $column = [];

    private bool $marks = false;

    /**
     * Per row in order, its group and, per column, the cell that occupies the slot; a slot no cell reaches is null.
     *
     * @return array<int, array{
     *     row: \MarkupCarve\Carve\Ast\Generated\TableRow,
     *     group: \MarkupCarve\Carve\Ast\Node,
     *     cells: array<int, \MarkupCarve\Carve\Ast\Generated\TableCell|null>,
     * }>
     */
    public function expand(Table $table): array
    {
        $this->collectRows($table);
        $this->place();
        $owner = [];
        $width = 0;
        foreach ($this->rows as $r => [$row]) {
            foreach ($row->children as $cell) {
                if ($cell instanceof TableCell) {
                    $width = max($width, $this->occupy($owner, $r, $cell));
                }
            }
        }
        $out = [];
        foreach ($this->rows as $r => [$row, $group]) {
            $cells = [];
            for ($c = 0; $c < $width; $c++) {
                $cells[] = $owner[$r][$c] ?? null;
            }
            $out[] = ['row' => $row, 'group' => $group, 'cells' => $cells];
        }

        return $out;
    }

    /**
     * @param array<int, array<int, \MarkupCarve\Carve\Ast\Generated\TableCell>> $owner
     * @param \MarkupCarve\Carve\Ast\Generated\TableCell $cell
     * @param int $r
     *
     * @return int The column after the last slot of the cell.
     */
    private function occupy(array &$owner, int $r, TableCell $cell): int
    {
        $c = $this->column[spl_object_id($cell)];
        if ($this->marks) {
            $by = match ($cell->span) {
                'colspan' => $owner[$r][$c - 1] ?? null,
                'rowspan' => $owner[$r - 1][$c] ?? null,
                default => null,
            };
            $owner[$r][$c] = $by ?? $cell;

            return $c + 1;
        }
        $cols = $this->count($cell->colspan);
        $rows = min($this->count($cell->rowspan), count($this->rows) - $r);
        for ($i = 0; $i < $rows; $i++) {
            for ($j = 0; $j < $cols; $j++) {
                $owner[$r + $i][$c + $j] ??= $cell;
            }
        }

        return $c + $cols;
    }

    /**
     * The rows of the head, body and foot groups in order; whether any cell is a span mark.
     */
    private function collectRows(Table $table): void
    {
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            foreach ($group->children as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $this->rows[] = [$row, $group];
                foreach ($row->children as $cell) {
                    if ($cell instanceof TableCell && $cell->span !== null) {
                        $this->marks = true;
                    }
                }
            }
        }
    }

    /**
     * The column of each cell, past the slots that spans above and before it cover.
     */
    private function place(): void
    {
        $taken = [];
        foreach ($this->rows as $r => [$row]) {
            $c = 0;
            foreach ($row->children as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                while (isset($taken[$r][$c])) {
                    $c++;
                }
                $this->column[spl_object_id($cell)] = $c;
                $cols = $this->marks ? 1 : $this->count($cell->colspan);
                $rows = $this->marks ? 1 : $this->count($cell->rowspan);
                for ($i = 0; $i < $rows; $i++) {
                    for ($j = 0; $j < $cols; $j++) {
                        $taken[$r + $i][$c + $j] = true;
                    }
                }
                $c += $cols;
            }
        }
    }

    private function count(?int $span): int
    {
        return $span !== null && $span > 1 ? min($span, 1000) : 1;
    }
}
