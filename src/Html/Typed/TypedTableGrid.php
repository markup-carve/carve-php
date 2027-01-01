<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Resolve\TableGrid as PlacedCells;
use MarkupCarve\Carve\Resolve\TakenColumns;
use MarkupCarve\Carve\Resolve\TypedTableGrid as PlacedGrid;

/**
 * The grid of a readonly table, as TableGrid builds it for the engine tree: the column of every cell and the spans a
 * cell writes. Spans come from `colspan` and `rowspan`, or, when any cell is a span mark, from the marks and the counts
 * no mark spells.
 *
 * @internal
 */
final class TypedTableGrid
{
    /**
     * @var array<\MarkupCarve\Carve\Html\Typed\TypedGridRow>
     */
    private array $rows = [];

    /**
     * @var array<int, int> Column by cell object id.
     */
    private array $column = [];

    /**
     * @var array<int, array{0: int, 1: int}> Rows and columns spanned, by owner cell object id, when the table has marks.
     */
    private array $derived = [];

    private bool $marks = false;

    public function __construct(private readonly Table $table)
    {
        $counted = [];
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            foreach ($group->children as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $this->rows[] = new TypedGridRow($row, $group);
                foreach ($row->children as $cell) {
                    $this->marks = $this->marks || ($cell instanceof TableCell && $cell->span !== null);
                    if ($cell instanceof TableCell && ($cell->colspan !== null || $cell->rowspan !== null)) {
                        $counted[] = $cell;
                    }
                }
            }
        }
        $this->place();
        if ($this->marks) {
            $this->derive();
            if ($this->hasImportedCount($counted)) {
                [$this->column, $this->derived] = (new PlacedGrid())->placed($table);
            }
        }
    }

    /**
     * C2-A-093: whether a cell has a count that the marks do not give.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\TableCell> $counted
     */
    private function hasImportedCount(array $counted): bool
    {
        foreach ($counted as $cell) {
            [$rows, $cols] = $this->derived[spl_object_id($cell)] ?? [1, 1];
            if (($cell->colspan ?? $cols) !== $cols || ($cell->rowspan ?? $rows) !== $rows) {
                return true;
            }
        }

        return false;
    }

    public function column(TableCell $cell): int
    {
        return $this->column[spl_object_id($cell)] ?? 0;
    }

    /**
     * @return array{0: int, 1: int} The rows and the columns the cell spans.
     */
    public function spans(TableCell $cell): array
    {
        if ($this->marks) {
            return $this->derived[spl_object_id($cell)] ?? [1, 1];
        }

        return [$this->count($cell->rowspan), $this->count($cell->colspan)];
    }

    /**
     * The row groups with their tags; a row span that leaves its group puts every row in one `<tbody>` (C2-H-059).
     *
     * @return array<\MarkupCarve\Carve\Html\Typed\TypedRowGroup>
     */
    public function groups(): array
    {
        $last = count($this->rows) - 1;
        foreach ($this->rows as $r => $entry) {
            foreach ($entry->row->children as $cell) {
                if (!$cell instanceof TableCell || $cell->span !== null) {
                    continue;
                }
                $span = $this->spans($cell)[0];
                if ($span > 1 && $this->rows[min($r + $span - 1, $last)]->group !== $entry->group) {
                    return [new TypedRowGroup('tbody', $this->rows[0], $this->rows)];
                }
            }
        }
        $out = [];
        foreach ($this->table->children as $group) {
            $tag = match (true) {
                $group instanceof TableHead => 'thead',
                $group instanceof TableBody => 'tbody',
                $group instanceof TableFoot => 'tfoot',
                default => null,
            };
            if ($tag === null) {
                continue;
            }
            $rows = [];
            foreach ($group->children as $row) {
                if ($row instanceof TableRow) {
                    $rows[] = new TypedGridRow($row, $group);
                }
            }
            if ($rows !== []) {
                $out[] = new TypedRowGroup($tag, $rows[0], $rows);
            }
        }

        return $out;
    }

    private function count(?int $value): int
    {
        return max(1, $value ?? 1);
    }

    /**
     * TableGrid::place(): each cell takes the first free column; under marks every cell is one column wide.
     */
    private function place(): void
    {
        $taken = new TakenColumns();
        foreach ($this->rows as $r => $entry) {
            $taken->startRow($r);
            $c = 0;
            foreach ($entry->row->children as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                $c = $taken->free($c, $r);
                $this->column[spl_object_id($cell)] = $c;
                $cols = $this->marks ? 1 : min($this->count($cell->colspan), PlacedCells::UNBOUNDED);
                $rows = $this->marks ? 1 : min($this->count($cell->rowspan), PlacedCells::UNBOUNDED);
                if ($rows > 1) {
                    $taken->take($c, $cols, $r + $rows - 1);
                }
                $c += $cols;
            }
        }
    }

    /**
     * The number of `<` cells directly behind a cell.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $line
     * @param int $at
     */
    private function runBehind(array $line, int $at): int
    {
        $run = 0;
        while (($line[$at + 1 + $run] ?? null) instanceof TableCell && $line[$at + 1 + $run]->span === TableCellSpan::Colspan) {
            $run++;
        }

        return $run;
    }

    /**
     * C2-B-172: the cell a mark touches. A mark beside a cell of several rows, below another column than the first one
     * or in another group joins nothing.
     *
     * @param \MarkupCarve\Carve\Ast\Enum\TableCellSpan|null $span
     * @param int $r
     * @param int $c
     * @param array<array<int, int>> $owner
     * @param array<int, array{0: int, 1: int}> $start
     * @param array<int, array{0: int, 1: int}> $end
     */
    private function target(?TableCellSpan $span, int $r, int $c, array $owner, array $start, array $end): ?int
    {
        $o = match ($span) {
            TableCellSpan::Colspan => $owner[$r][$c - 1] ?? null,
            TableCellSpan::Rowspan => $owner[$r - 1][$c] ?? null,
            default => null,
        };
        if ($o === null) {
            return null;
        }
        $joins = $span === TableCellSpan::Colspan
            ? $start[$o][0] === $r && $end[$o][0] === $r
            : $start[$o][1] === $c && $this->rows[$r - 1]->group === $this->rows[$r]->group;

        return $joins ? $o : null;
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
     * TableGrid::deriveSpans(): a mark extends the cell to its left or above; the owner spans to its farthest mark.
     */
    private function derive(): void
    {
        $owner = [];
        $start = [];
        $end = [];
        foreach ($this->rows as $r => $entry) {
            $line = $entry->row->children;
            $wide = null;
            $wideEnd = 0;
            foreach ($line as $at => $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                $id = spl_object_id($cell);
                $c = $this->column[$id];
                if ($wide !== null && $at < $wideEnd) {
                    $owner[$r][$c] = $wide;

                    continue;
                }
                $o = $this->target($cell->span, $r, $c, $owner, $start, $end);
                if ($o !== null && $cell->span === TableCellSpan::Rowspan && $end[$o][1] > $c) {
                    // C2-B-172: below a wider cell, the run behind the `^` has to cover exactly the other columns.
                    $wide = $o = $this->runBehind($line, $at) === $end[$o][1] - $c ? $o : null;
                    $wideEnd = $at + 1 + ($o === null ? 0 : $end[$o][1] - $c);
                }
                if ($o === null) {
                    $o = $id;
                    $start[$id] = [$r, $c];
                    $end[$id] = [$r, $c];
                } else {
                    $end[$o] = $this->reach($end[$o], $r, $c);
                }
                $owner[$r][$c] = $o;
            }
        }
        foreach ($start as $id => [$r, $c]) {
            $this->derived[$id] = [$end[$id][0] - $r + 1, $end[$id][1] - $c + 1];
        }
    }
}
