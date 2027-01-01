<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use function count;
use function is_int;

/**
 * The cell grid of a table: every row of every group in order, and the column each cell starts in.
 * With span marks in the tree (C2-B-172) every cell, a mark cell included, holds one slot, but a count
 * no mark spells, as an import gives it, takes its slots; without marks the counts place the cells.
 *
 * @internal
 */
final class TableGrid
{
    /**
     * No table has as many rows or columns, and a sum of such counts stays an integer.
     *
     * @var int
     */
    public const UNBOUNDED = 2 ** 31;

    /**
     * An expanded grid has an entry per slot, so a supplied count takes at most this many.
     *
     * @var int
     */
    private const EXPANDED = 1000;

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
     * With marks in the tree, the rows and columns of each cell whose counts no mark spells, by spl_object_id.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private array $spanned = [];

    /**
     * @param int $limit The most rows or columns that a count takes slots in.
     */
    private function __construct(private readonly int $limit)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Node $table
     * @param bool $complete False when only the head columns are read: without span marks the rows below the last
     *   head row are not placed, since a row's columns depend only on the rows above it.
     * @param int $limit
     *
     * @return self
     */
    public static function of(Node $table, bool $complete = true, int $limit = self::UNBOUNDED): self
    {
        $grid = new self($limit);
        $grid->collectRows($table);
        $limit = count($grid->rows);
        if (!$complete && !$grid->marks) {
            while ($limit > 0 && $grid->rows[$limit - 1][1]->kind !== NodeType::TableHead) {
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
        $grid = self::of($table, limit: self::EXPANDED);
        $owner = [];
        $width = 0;
        foreach ($grid->rows as $r => [$row]) {
            foreach ($row->children ?? [] as $cell) {
                if ($cell->kind === NodeType::TableCell) {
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
        if ($this->marks && !isset($this->spanned[spl_object_id($cell)])) {
            $by = match ($cell->f['span'] ?? null) {
                'colspan' => $owner[$r][$c - 1] ?? null,
                'rowspan' => $owner[$r - 1][$c] ?? null,
                default => null,
            };
            $owner[$r][$c] = $by ?? $cell;

            return $c + 1;
        }
        [$rows, $cols] = $this->spanned[spl_object_id($cell)] ?? [$this->count($cell, 'rowspan'), $this->count($cell, 'colspan')];
        $rows = min($rows, count($this->rows) - $r);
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
            if ($group->kind !== NodeType::TableHead && $group->kind !== NodeType::TableBody && $group->kind !== NodeType::TableFoot) {
                continue;
            }
            foreach ($group->children ?? [] as $row) {
                if ($row->kind !== NodeType::TableRow) {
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
     * The column of each cell, past the slots that spans above and before it cover. With marks in the tree a count
     * takes its slots only where no mark spells it (C2-A-093): a colspan with no `<` behind it, a rowspan with no `^`
     * below it in the next row.
     *
     * @param int $limit The number of rows to place.
     *
     * @return void
     */
    private function place(int $limit): void
    {
        $taken = new TakenColumns();
        $pending = [];
        for ($r = 0; $r < $limit; $r++) {
            $cells = array_values($this->rows[$r][0]->children ?? []);
            $c = 0;
            $taken->startRow($r);
            foreach ($cells as $at => $cell) {
                if ($cell->kind !== NodeType::TableCell) {
                    continue;
                }
                $c = $taken->free($c, $r);
                if ($pending !== []) {
                    $c = $this->nextFree($taken, $pending, $r, $c, $cells, $at);
                }
                $id = spl_object_id($cell);
                $this->column[$id] = $c;
                $this->rowIndex[$id] = $r;
                if (!isset($cell->f['colspan']) && !isset($cell->f['rowspan'])) {
                    $c++;

                    continue;
                }
                [$rows, $cols, $width] = $this->slots($cells, $at);
                if ($this->marks && $rows > 1) {
                    $pending[$c] = [$r, $rows, $width, $cell];
                    $rows = 1;
                }
                if ($rows > 1) {
                    $taken->take($c, $cols, $r + $rows - 1);
                }
                $c += $cols;
            }
            foreach ($pending as $at => $held) {
                if ($held[0] < $r) {
                    // No cell of the first row below reached the span, so no `^` spells it.
                    unset($pending[$at]);
                    $this->takeImported($taken, $held, $at);
                }
            }
        }
    }

    /**
     * A row span no `^` spells takes its slots in the rows below its cell.
     *
     * @param \MarkupCarve\Carve\Resolve\TakenColumns $taken
     * @param array{0: int, 1: int, 2: int, 3: \MarkupCarve\Carve\Node} $held
     * @param int $c
     */
    private function takeImported(TakenColumns $taken, array $held, int $c): void
    {
        $this->spanned[spl_object_id($held[3])] = [$held[1], $held[2]];
        $taken->take($c, $held[2], $held[0] + $held[1] - 1);
    }

    /**
     * The first free column from `$c`. A row span waiting at a column is decided by the first cell that reaches it:
     * a `^` there spells it, otherwise it is imported and takes its slots.
     *
     * @param \MarkupCarve\Carve\Resolve\TakenColumns $taken
     * @param array<int, array{0: int, 1: int, 2: int, 3: \MarkupCarve\Carve\Node}> $pending
     * @param int $r
     * @param int $c
     * @param array<int, \MarkupCarve\Carve\Node> $cells
     * @param int $at
     */
    private function nextFree(TakenColumns $taken, array &$pending, int $r, int $c, array $cells, int $at): int
    {
        while (true) {
            $c = $taken->free($c, $r);
            $held = $pending[$c] ?? null;
            if ($held === null || $held[0] >= $r) {
                return $c;
            }
            unset($pending[$c]);
            if (($cells[$at]->f['span'] ?? null) === 'rowspan') {
                // The `^` cells hold the first column; the cell's other columns stay taken in the rows it spans, unless
                // the run of `<` cells that C2-B-172 asks for holds them.
                if ($held[2] > 1 && self::runBehind($cells, $at) !== $held[2] - 1) {
                    $this->spanned[spl_object_id($held[3])] = [$held[1], $held[2]];
                    $taken->take($c + 1, $held[2] - 1, $held[0] + $held[1] - 1);
                }

                return $c;
            }
            $this->takeImported($taken, $held, $c);
        }
    }

    /**
     * The rows and columns a cell takes before its row span is decided, and the columns it spans. With marks in the
     * tree a `<` behind the cell spells its colspan, so the cell takes one slot and spans its marks.
     *
     * @param array<int, \MarkupCarve\Carve\Node> $cells
     * @param int $at
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function slots(array $cells, int $at): array
    {
        $cell = $cells[$at];
        $cols = isset($cell->f['colspan']) ? $this->count($cell, 'colspan') : 1;
        $rows = isset($cell->f['rowspan']) ? $this->count($cell, 'rowspan') : 1;
        if (!$this->marks) {
            return [$rows, $cols, $cols];
        }
        if (isset($cell->f['span'])) {
            return [1, 1, 1];
        }
        $marked = self::runBehind($cells, $at);
        if ($marked > 0 || $cols === 1) {
            return [$rows, 1, $marked + 1];
        }
        $this->spanned[spl_object_id($cell)] = [1, $cols];

        return [$rows, $cols, $cols];
    }

    /**
     * The number of `<` cells directly behind a cell.
     *
     * @param array<int, \MarkupCarve\Carve\Node> $cells
     * @param int $at
     */
    private static function runBehind(array $cells, int $at): int
    {
        $run = 0;
        while (($cells[$at + $run + 1]->f['span'] ?? null) === 'colspan') {
            $run++;
        }

        return $run;
    }

    private function count(Node $cell, string $field): int
    {
        return min(self::written($cell, $field), $this->limit);
    }

    /**
     * C2-H-058: the count that an output writes.
     */
    public static function written(Node $cell, string $field): int
    {
        $count = $cell->f[$field] ?? 1;

        return is_int($count) ? max(1, $count) : 1;
    }

    /**
     * C2-B-172, C2-B-183: derives colspan and rowspan of the covering cells from the span marks.
     *
     * @param bool $keepImported Whether a count no mark gives stays, as on a supplied tree (C2-A-093, C2-A-135);
     *     otherwise every count is the one a parse of the marks reads back.
     *
     * @return array<int, array<string, true>> The axes in which a mark joins each covering cell, by spl_object_id;
     *     both for a mark that joins a cell, since its own counts cover nothing.
     */
    public function deriveSpans(bool $keepImported = false): array
    {
        if (!$this->marks) {
            return [];
        }
        $owner = [];
        $cells = [];
        $ends = [];
        $joined = [];
        foreach ($this->rows as $r => [$row]) {
            $wideEnd = 0;
            $line = array_values($row->children ?? []);
            foreach ($line as $at => $cell) {
                if ($cell->kind !== NodeType::TableCell) {
                    continue;
                }
                $id = spl_object_id($cell);
                $c = $this->column[$id];
                $span = $cell->f['span'] ?? null;
                $o = null;
                if ($span === 'colspan') {
                    $o = $this->cellBeside($r, $owner[$r][$c - 1] ?? null, $ends, $at < $wideEnd);
                } elseif ($span === 'rowspan') {
                    $o = $this->cellAbove($r, $c, $owner[$r - 1][$c] ?? null);
                    [$o, $wideEnd] = $o === null ? [null, 0] : $this->joinedRun($line, $at, $o, $this->width($cells[$o], $ends[$o][1]));
                }
                if ($o === null) {
                    $o = $id;
                    $cells[$id] = $cell;
                    $ends[$id] = [$r, $c];
                } else {
                    $ends[$o] = $this->reach($ends[$o], $r, $c);
                    $joined[$o][$this->axis((string)$span, $at < $wideEnd)] = true;
                    $joined[$id] = ['colspan' => true, 'rowspan' => true];
                }
                $owner[$r][$c] = $o;
            }
        }
        $this->writeCounts($cells, $ends, $joined, $keepImported);

        return $joined;
    }

    /**
     * @param array{0: int, 1: int} $end
     * @param int $r
     * @param int $c
     *
     * @return array{0: int, 1: int}
     */
    private function reach(array $end, int $r, int $c): array
    {
        return [max($end[0], $r), max($end[1], $c)];
    }

    /**
     * C2-B-172: below a wider cell, the run behind the `^` has to cover exactly the other columns.
     *
     * @param array<int, \MarkupCarve\Carve\Node> $line
     * @param int $at
     * @param int $o The cell above.
     * @param int $width
     *
     * @return array{0: int|null, 1: int} The cell that the `^` joins and the end of its run.
     */
    private function joinedRun(array $line, int $at, int $o, int $width): array
    {
        return $width === 1 || self::runBehind($line, $at) === $width - 1 ? [$o, $at + $width] : [null, 0];
    }

    /**
     * A `<` behind a `^` continues the mark of the rows, so it says nothing of the columns of the cell above.
     */
    private function axis(string $span, bool $inRun): string
    {
        return $inRun ? 'rowspan' : $span;
    }

    private function width(Node $cell, int $lastColumn): int
    {
        return max($lastColumn - $this->column[spl_object_id($cell)] + 1, self::written($cell, 'colspan'));
    }

    /**
     * @param int $r
     * @param int|null $o The cell that covers the column before the mark.
     * @param array<int, array{0: int, 1: int}> $ends
     * @param bool $inRun Whether the mark belongs to the run of a `^` that joined.
     */
    private function cellBeside(int $r, ?int $o, array $ends, bool $inRun): ?int
    {
        return $inRun || ($o !== null && $this->rowIndex[$o] === $r && $ends[$o][0] === $r) ? $o : null;
    }

    /**
     * @param int $r
     * @param int $c
     * @param int|null $o The cell that covers the column of the mark in the row above.
     */
    private function cellAbove(int $r, int $c, ?int $o): ?int
    {
        return $o !== null && $this->rows[$r - 1][1] === $this->rows[$r][1] && $this->column[$o] === $c ? $o : null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $cells The covering cells, by spl_object_id.
     * @param array<int, array{0: int, 1: int}> $ends The last row and column each covering cell reaches.
     * @param array<int, array<string, true>> $joined The axes in which a mark joins each covering cell.
     * @param bool $keepImported
     */
    private function writeCounts(array $cells, array $ends, array $joined, bool $keepImported): void
    {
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
