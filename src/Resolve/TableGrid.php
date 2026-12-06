<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Node;

/**
 * The cell grid of a table: every row of every group in order, and the column each cell starts in.
 * With span marks in the tree (C2-B-172) every cell, a mark cell included, holds one slot; without
 * them the counts of a supplied tree place the cells.
 *
 * @internal
 */
final class TableGrid
{
    /**
     * Rows in order, each with its group node.
     *
     * @var array<array{0: \MarkupCarve\Carve\Node, 1: \MarkupCarve\Carve\Node}>
     */
    public array $rows = [];

    /**
     * Starting column per cell, by spl_object_id.
     *
     * @var array<int, int>
     */
    public array $column = [];

    /**
     * Row index per cell, by spl_object_id.
     *
     * @var array<int, int>
     */
    public array $rowIndex = [];

    public bool $marks = false;

    /**
     * @param \MarkupCarve\Carve\Node $table
     * @param bool $complete False when only the head columns are read: without span marks the rows below the last
     *   head row are not placed, since a row's columns depend only on the rows above it.
     *
     * @return self
     */
    public static function of(Node $table, bool $complete = true): self
    {
        $grid = new self();
        $grid->collectRows($table);
        $limit = count($grid->rows);
        if (!$complete && !$grid->marks) {
            while ($limit > 0 && $grid->rows[$limit - 1][1]->type !== 'table_head') {
                $limit--;
            }
        }
        $grid->place($limit);

        return $grid;
    }

    /**
     * The grid with spans filled in: per row in order, its group and, per column, the cell that occupies the slot.
     * A cell spanning columns or rows fills every slot it covers, a span mark gives the slot to the cell it extends,
     * and a slot no cell reaches is null; every row has as many columns as the widest.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return array<int, array{
     *     row: \MarkupCarve\Carve\Node,
     *     group: \MarkupCarve\Carve\Node,
     *     cells: array<int, \MarkupCarve\Carve\Node|null>,
     * }>
     */
    public static function expand(Node $table): array
    {
        $grid = self::of($table);
        $owner = [];
        $width = 0;
        foreach ($grid->rows as $r => [$row]) {
            foreach ($row->children ?? [] as $cell) {
                if ($cell->type === 'table_cell') {
                    $width = max($width, $grid->occupy($owner, $r, $cell));
                }
            }
        }
        $out = [];
        foreach ($grid->rows as $r => [$row, $group]) {
            $cells = [];
            for ($c = 0; $c < $width; $c++) {
                $cells[] = $owner[$r][$c] ?? null;
            }
            $out[] = ['row' => $row, 'group' => $group, 'cells' => $cells];
        }

        return $out;
    }

    /**
     * Marks the slots `$cell` occupies in `$owner`: a span mark takes the owner of the slot it extends, any other cell
     * its counts unless the tree has marks.
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Node>> $owner
     * @param int $r
     * @param \MarkupCarve\Carve\Node $cell
     *
     * @return int The column after the last slot of the cell.
     */
    private function occupy(array &$owner, int $r, Node $cell): int
    {
        $c = $this->column[spl_object_id($cell)];
        if ($this->marks) {
            $by = match ($cell->f['span'] ?? null) {
                'colspan' => $owner[$r][$c - 1] ?? null,
                'rowspan' => $owner[$r - 1][$c] ?? null,
                default => null,
            };
            $owner[$r][$c] = $by ?? $cell;

            return $c + 1;
        }
        $cols = self::count($cell, 'colspan');
        $rows = min(self::count($cell, 'rowspan'), count($this->rows) - $r);
        for ($i = 0; $i < $rows; $i++) {
            for ($j = 0; $j < $cols; $j++) {
                $owner[$r + $i][$c + $j] ??= $cell;
            }
        }

        return $c + $cols;
    }

    /**
     * The rows of the head, body and foot groups in order; whether any cell is a span mark.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return void
     */
    private function collectRows(Node $table): void
    {
        foreach ($table->children ?? [] as $group) {
            if ($group->type !== 'table_head' && $group->type !== 'table_body' && $group->type !== 'table_foot') {
                continue;
            }
            foreach ($group->children ?? [] as $row) {
                if ($row->type !== 'table_row') {
                    continue;
                }
                $this->rows[] = [$row, $group];
                foreach ($row->children ?? [] as $cell) {
                    if (isset($cell->f['span'])) {
                        $this->marks = true;
                    }
                }
            }
        }
    }

    /**
     * The column of each cell, past the slots that spans above and before it cover.
     *
     * @param int $limit The number of rows to place.
     *
     * @return void
     */
    private function place(int $limit): void
    {
        $taken = [];
        for ($r = 0; $r < $limit; $r++) {
            $row = $this->rows[$r][0];
            $c = 0;
            foreach ($row->children ?? [] as $cell) {
                if ($cell->type !== 'table_cell') {
                    continue;
                }
                while (isset($taken[$r][$c])) {
                    $c++;
                }
                $id = spl_object_id($cell);
                $this->column[$id] = $c;
                $this->rowIndex[$id] = $r;
                $cols = $this->marks || !isset($cell->f['colspan']) ? 1 : self::count($cell, 'colspan');
                $rows = $this->marks || !isset($cell->f['rowspan']) ? 1 : self::count($cell, 'rowspan');
                if ($cols === 1 && $rows === 1) {
                    $taken[$r][$c++] = true;

                    continue;
                }
                for ($i = 0; $i < $rows; $i++) {
                    for ($j = 0; $j < $cols; $j++) {
                        $taken[$r + $i][$c + $j] = true;
                    }
                }
                $c += $cols;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $cell
     * @param string $field
     *
     * @return int
     */
    public static function count(Node $cell, string $field): int
    {
        $v = $cell->f[$field] ?? 1;

        return is_int($v) && $v > 1 ? min($v, 1000) : 1;
    }

    /**
     * C2-B-172, C2-B-183: derives colspan and rowspan of the covering cells from the span marks.
     *
     * @param bool $keepImported Whether a count no mark gives stays, as on a supplied tree (C2-A-093, C2-A-135);
     *     otherwise every count is the one a parse of the marks reads back.
     *
     * @return void
     */
    public function deriveSpans(bool $keepImported = false): void
    {
        if (!$this->marks) {
            return;
        }
        $owner = [];
        $cells = [];
        $ends = [];
        $joined = [];
        foreach ($this->rows as $r => [$row]) {
            foreach ($row->children ?? [] as $cell) {
                if ($cell->type !== 'table_cell') {
                    continue;
                }
                $id = spl_object_id($cell);
                $c = $this->column[$id];
                $span = $cell->f['span'] ?? null;
                $o = null;
                if ($span === 'colspan') {
                    $o = $owner[$r][$c - 1] ?? null;
                } elseif ($span === 'rowspan') {
                    $o = $owner[$r - 1][$c] ?? null;
                }
                if ($o === null) {
                    $o = $id;
                    $cells[$id] = $cell;
                    $ends[$id] = [$r, $c];
                } else {
                    $ends[$o] = [max($ends[$o][0], $r), max($ends[$o][1], $c)];
                    $joined[$o][(string)$span] = true;
                }
                $owner[$r][$c] = $o;
            }
        }
        foreach ($cells as $id => $cell) {
            $counts = [
                'colspan' => $ends[$id][1] - $this->column[$id] + 1,
                'rowspan' => $ends[$id][0] - $this->rowIndex[$id] + 1,
            ];
            foreach ($counts as $field => $n) {
                if ($keepImported && isset($cell->f[$field]) && !isset($joined[$id][$field])) {
                    continue;
                }
                unset($cell->f[$field]);
                if ($n > 1) {
                    $cell->f[$field] = $n;
                }
            }
        }
    }
}
