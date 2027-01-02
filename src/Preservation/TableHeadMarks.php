<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Export\Typed\TypedTableSlots;

/**
 * C2-B-213: the alignment each column takes from the head, and the alignments a Markdown table writes.
 *
 * @internal
 */
final class TableHeadMarks
{
    /**
     * The `align` mark of the last header cell in the head that starts in each column and has one.
     *
     * @var array<int, string>
     */
    public readonly array $align;

    /**
     * The same for `valign`.
     *
     * @var array<int, string>
     */
    public readonly array $valign;

    public function __construct(Table $table)
    {
        $grid = new TableHeadGrid($table);
        $align = [];
        $valign = [];
        foreach ($grid->headCells() as [$cell, $column]) {
            if (!$cell->header) {
                continue;
            }
            if ($cell->align !== null) {
                $align[$column] = $cell->align->value;
            }
            if ($cell->valign !== null) {
                $valign[$column] = $cell->valign->value;
            }
        }

        $this->align = $align;
        $this->valign = $valign;
    }

    /**
     * A row whose cells are all header cells or span marks.
     */
    public function fullHeader(TableRow $row): bool
    {
        foreach ($row->children as $cell) {
            if (!$cell instanceof TableCell || !$cell->header && $cell->span === null) {
                return false;
            }
        }

        return $row->children !== [];
    }

    /**
     * The delimiter-row alignments of a Markdown table: the head marks and column alignments, and below a row that is
     * not a header row, the first cell alignment of each column.
     *
     * @return array<int, string>
     */
    public function markdownAlignments(Table $table, TypedTableSlots $placed): array
    {
        $alignments = $this->columnAlignments($table);
        if ($placed->rows !== [] && $this->fullHeader($placed->rows[0]->row)) {
            return $alignments;
        }
        foreach ($placed->rows as $row) {
            foreach ($row->cells as $at => $cell) {
                if ($cell->align !== null) {
                    $alignments[$row->slots[$at]] ??= $cell->align->value;
                }
            }
        }

        return $alignments;
    }

    /**
     * Per column, its head mark, else its own or resolved alignment.
     *
     * @return array<int, string>
     */
    private function columnAlignments(Table $table): array
    {
        $alignments = [];
        foreach ($table->columns as $at => $column) {
            $align = $this->align[$at] ?? ($column->align ?? $column->resolvedAlign)?->value;
            if ($align !== null) {
                $alignments[$at] = $align;
            }
        }

        return $alignments;
    }
}
