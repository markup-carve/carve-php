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
     * Cells take slots in at most this many rows or columns (TableGrid::count()).
     *
     * @var int
     */
    private const MAX_SPAN = 1000;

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

        return [max(1, $cell->rowspan ?? 1), max(1, $cell->colspan ?? 1)];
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
        return $value !== null && $value > 1 ? min($value, self::MAX_SPAN) : 1;
    }

    /**
     * TableGrid::place(): each cell takes the first free column; under marks every cell is one column wide.
     */
    private function place(): void
    {
        $taken = [];
        foreach ($this->rows as $r => $entry) {
            $row = $entry->row;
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

    /**
     * TableGrid::deriveSpans(): a mark extends the cell to its left or above; the owner spans to its farthest mark.
     */
    private function derive(): void
    {
        $owner = [];
        $start = [];
        $end = [];
        foreach ($this->rows as $r => $entry) {
            $row = $entry->row;
            foreach ($row->children as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                $id = spl_object_id($cell);
                $c = $this->column[$id];
                $o = match ($cell->span) {
                    TableCellSpan::Colspan => $owner[$r][$c - 1] ?? null,
                    TableCellSpan::Rowspan => $owner[$r - 1][$c] ?? null,
                    default => null,
                };
                // C2-B-172: a mark beside a cell of several rows, below one of several columns or in another group joins nothing.
                if (
                    $o !== null && ($cell->span === TableCellSpan::Colspan
                    ? $start[$o][0] !== $r || $end[$o][0] !== $r
                    : $start[$o][1] !== $c || $end[$o][1] !== $c || $this->rows[$r - 1]->group !== $entry->group)
                ) {
                    $o = null;
                }
                if ($o === null) {
                    $o = $id;
                    $start[$id] = [$r, $c];
                    $end[$id] = [$r, $c];
                } else {
                    $end[$o] = [max($end[$o][0], $r), max($end[$o][1], $c)];
                }
                $owner[$r][$c] = $o;
            }
        }
        foreach ($start as $id => [$r, $c]) {
            $this->derived[$id] = [$end[$id][0] - $r + 1, $end[$id][1] - $c + 1];
        }
    }
}
