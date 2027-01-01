<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * One walk of `SpanMarks::of()` over the rows of a table: the cells of each changed row and the cells whose row span
 * has no spelling (C2-W-145).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SpanMarksWalk
{
    /**
     * @var array<string, array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>>
     */
    public array $rows = [];

    /**
     * @var array<string>
     */
    public array $unspelled = [];

    /**
     * The row span from above that holds each column of the group: the path of its cell, the rows it still takes,
     * its width, whether a shorter row cut it.
     *
     * @var array<int, array{0: string, 1: int, 2: int, 3: bool}>
     */
    private array $pending = [];

    /**
     * The cells of the row being walked, with the marks added.
     *
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>
     */
    private array $out = [];

    private int $column = 0;

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    public function implicit(Node $node): bool
    {
        $read = $this->read;
        foreach ($read->childList($node) as $group) {
            foreach ($group instanceof Comment ? [] : $read->childList($group) as $row) {
                foreach ($row instanceof TableRow ? $read->childList($row) : [] as $cell) {
                    if (($read->colspan($cell) ?? 1) > 1 || ($read->rowspan($cell) ?? 1) > 1) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return void
     */
    public function table(Node $node, string $path): void
    {
        foreach ($this->read->childList($node) as $g => $group) {
            if ($group instanceof Comment) {
                continue;
            }
            $this->group($group, $path . '/children/' . $g);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $group
     * @param string $path
     *
     * @return void
     */
    private function group(Node $group, string $path): void
    {
        $this->pending = [];
        foreach ($this->read->childList($group) as $r => $row) {
            if (!$row instanceof TableRow) {
                continue;
            }
            $rowPath = $path . '/children/' . $r;
            $cells = $this->row($row, $rowPath);
            if ($cells !== null) {
                $this->rows[$rowPath] = $cells;
            }
        }
        // A row span that reaches past the last row of its group has no row for its marks.
        foreach ($this->pending as [$at, $left]) {
            if ($left > 0) {
                $this->addUnspelled($at);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $row
     * @param string $path
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>|null The cells with the
     *   marks added, or null when none was added.
     */
    private function row(Node $row, string $path): ?array
    {
        if ($this->isApart($row)) {
            return null;
        }
        $read = $this->read;
        $this->out = [];
        $this->column = 0;
        $changed = false;
        $isOpen = false;
        $children = $read->childList($row);
        $cells = array_values($children);
        $keys = array_keys($children);
        foreach ($cells as $n => $cell) {
            // A `<` with no cell before it joins nothing.
            if ($read->span($cell) === 'colspan' && $isOpen) {
                $this->cover($this->column);
            }
            $isMarked = $this->takePending($cells, $n);
            $changed = $isMarked || $changed;
            $isOpen = $read->span($cell) === null || ($isOpen && !$isMarked && $read->span($cell) === 'colspan');
            $at = $path . '/children/' . $keys[$n];
            $this->out[] = [$cell, $at];
            if ($read->span($cell) === 'rowspan' && isset($this->pending[$this->column])) {
                $this->pending[$this->column][1]--;
            }
            $colspan = $read->writtenColspan($cells, $n);
            $missing = $this->addColumns($cells, $n, $colspan, $at);
            $changed = $changed || $missing > 0;
            for ($covered = 1; $covered <= $missing; $covered++) {
                $this->cover($this->column + $covered);
            }
            $rowspan = $read->rowspan($cell) ?? 1;
            if ($rowspan > 1) {
                $width = max($colspan, 1 + $this->markedColumns($cells, $n, count($cells)));
                $this->pending[$this->column] = [$at, $rowspan - 1, $width, false];
            }
            $this->column += 1 + $missing;
        }
        $changed = $this->takePending($cells, count($cells)) || $changed;
        // A row span that no cell of this row reaches has no place in it.
        foreach ($this->pending as $start => $held) {
            if ($start >= $this->column && $held[1] > 0) {
                $this->pending[$start][1]--;
                $this->pending[$start][3] = true;
                $this->addUnspelled($held[0]);
            }
        }

        return $changed ? $this->out : null;
    }

    /**
     * Whether no span starts in the row, marks a cell of it or reaches it from above.
     */
    private function isApart(Node $row): bool
    {
        foreach ($this->pending as [, $left]) {
            if ($left > 0) {
                return false;
            }
        }
        foreach ($this->read->childList($row) as $cell) {
            if (
                !$cell instanceof TableCell || $cell->span !== null || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $cells
     * @param int $n
     * @param int $colspan
     * @param string $at The path of the cell.
     *
     * @return int
     */
    private function addColumns(array $cells, int $n, int $colspan, string $at): int
    {
        if ($this->read->has($cells[$n], 'span')) {
            return 0;
        }
        $missing = $colspan - 1 - $this->markedColumns($cells, $n, $colspan);
        for ($k = 0; $k < $missing; $k++) {
            $this->out[] = [$this->read->spanMark('colspan'), $at];
        }

        return $missing;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $cells
     * @param int $at
     * @param int $colspan
     *
     * @return int
     */
    private function markedColumns(array $cells, int $at, int $colspan): int
    {
        $held = 0;
        while ($held < $colspan - 1 && $this->read->span($cells[$at + 1 + $held] ?? null) === 'colspan') {
            $held++;
        }

        return $held;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $cells
     * @param int $n The next cell of the row.
     *
     * @return bool Whether a mark was added.
     */
    private function takePending(array $cells, int $n): bool
    {
        $next = $cells[$n] ?? null;
        $added = false;
        // A `^` the tree holds at the column is the mark of its row, so none is added.
        while (isset($this->pending[$this->column]) && $this->pending[$this->column][1] > 0 && $this->read->span($next) !== 'rowspan') {
            [$at, , $width, $isCut] = $this->pending[$this->column];
            // A `^` with no cell right above it is text, so an empty cell holds each column.
            $this->out[] = [$isCut ? $this->read->emptyCell() : $this->read->spanMark('rowspan'), $at];
            // C2-B-172: below a wider cell, the `^` joins with one `<` for each other column. The row may start with some.
            $missing = $width - ($isCut ? 0 : $this->markedColumns($cells, $n - 1, $width));
            for ($behind = 1; $behind < $missing; $behind++) {
                $this->out[] = [$isCut ? $this->read->emptyCell() : $this->read->spanMark('colspan'), $at];
            }
            $added = true;
            $this->pending[$this->column][1]--;
            $this->column += $missing;
        }

        return $added;
    }

    /**
     * Ends a row span from above in a column that a cell of this row covers: a `^` below that cell joins nothing.
     */
    private function cover(int $column): void
    {
        if (($this->pending[$column][1] ?? 0) > 0) {
            $this->addUnspelled($this->pending[$column][0]);
            $this->pending[$column][1] = 0;
        }
    }

    private function addUnspelled(string $at): void
    {
        if (!in_array($at, $this->unspelled, true)) {
            $this->unspelled[] = $at;
        }
    }
}
