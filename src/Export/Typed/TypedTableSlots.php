<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Resolve\TypedTableGrid;

/**
 * Where the cells of a table stand in an export, which has no spans: each cell in the column it starts in, and an empty
 * slot wherever a cell covers one (C2-A-093, C2-B-172).
 *
 * @internal
 */
final class TypedTableSlots
{
    /**
     * @var list<\MarkupCarve\Carve\Export\Typed\TypedPlacedRow>
     */
    public array $rows = [];

    /**
     * The slots that the cells and their spans take.
     */
    public int $width = 0;

    private bool $counts = false;

    public function __construct(Table $table)
    {
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            foreach ($group->children as $row) {
                if ($row instanceof TableRow) {
                    $cells = $this->cells($row);
                    $columns = array_keys($cells);
                    $this->width = max($this->width, count($cells));
                    $this->rows[] = new TypedPlacedRow($row, $group, $cells, $columns, $columns);
                }
            }
        }
        $declared = count($table->columns);
        if (!$this->counts || $this->oneSlotEach()) {
            if ($this->width <= $declared) {
                return;
            }
        } else {
            foreach ((new TypedTableGrid())->cellColumns($table) as $at => $columns) {
                $this->rows[$at]->columns = $this->rows[$at]->slots = $columns;
            }
        }
        $this->assignSlots($declared);
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\TableCell>
     */
    private function cells(TableRow $row): array
    {
        $cells = [];
        foreach ($row->children as $cell) {
            if (!$cell instanceof TableCell) {
                throw new UnsupportedNode();
            }
            $this->counts = $this->counts || $cell->colspan !== null || $cell->rowspan !== null;
            $cells[] = $cell;
        }

        return $cells;
    }

    /**
     * Whether marks spell every count, as in a parsed table: then each cell holds one slot and starts at its own index.
     */
    private function oneSlotEach(): bool
    {
        foreach ($this->rows as $r => $row) {
            foreach ($row->cells as $at => $cell) {
                if ($cell->span === null && !$this->spelled($row->cells, $this->rows[$r + 1]->cells ?? [], $at)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * C2-A-093, C2-B-172: a colspan with a `<` behind it, a rowspan with a `^` below it and the run of `<` of the cell.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\TableCell> $cells
     * @param list<\MarkupCarve\Carve\Ast\Node\TableCell> $below
     * @param int $at
     */
    private function spelled(array $cells, array $below, int $at): bool
    {
        $wide = ($cells[$at]->colspan ?? 1) > 1;
        $high = ($cells[$at]->rowspan ?? 1) > 1;
        if (!$wide && !$high) {
            return true;
        }
        $marked = $this->runBehind($cells, $at);
        if (!$high) {
            return $marked > 0;
        }

        return ($below[$at] ?? null)?->span === TableCellSpan::Rowspan
            && ($wide ? $marked > 0 && $this->runBehind($below, $at) === $marked : $marked === 0);
    }

    /**
     * The number of `<` cells directly behind a cell.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\TableCell> $cells
     * @param int $at
     */
    private function runBehind(array $cells, int $at): int
    {
        $end = $at + 1;
        while (($cells[$end] ?? null)?->span === TableCellSpan::Colspan) {
            $end++;
        }

        return $end - $at - 1;
    }

    /**
     * Past the declared columns only those that a cell starts in take a slot, so a large count writes no slots.
     */
    private function assignSlots(int $declared): void
    {
        $this->width = 0;
        $further = [];
        foreach ($this->rows as $row) {
            foreach ($row->columns as $at => $column) {
                if ($column >= $declared) {
                    $further[$column] = true;
                } else {
                    $this->width = max($this->width, min($declared, $column + ($row->cells[$at]->colspan ?? 1)));
                }
            }
        }
        if ($further === []) {
            return;
        }
        ksort($further);
        $slots = array_flip(array_keys($further));
        foreach ($this->rows as $row) {
            $row->slots = array_map(
                static fn (int $column): int => isset($slots[$column]) ? $declared + $slots[$column] : $column,
                $row->columns,
            );
        }
        $this->width = $declared + count($further);
    }
}
