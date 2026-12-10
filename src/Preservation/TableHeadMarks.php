<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;

/**
 * C2-B-213: the alignment each column takes from the head, and the alignments a Markdown table writes.
 *
 * @internal
 */
final class TableHeadMarks
{
    /**
     * The `align` mark of the last head cell that starts in each column and has one.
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
    public function markdownAlignments(Table $table): array
    {
        $rows = $this->rows($table);
        $alignments = $this->columnAlignments($table);
        if ($rows !== [] && $this->fullHeader($rows[0])) {
            return $alignments;
        }
        foreach ($rows as $row) {
            foreach ($row->children as $at => $cell) {
                if ($cell instanceof TableCell && !isset($alignments[$at]) && $cell->align !== null) {
                    $alignments[$at] = $cell->align->value;
                }
            }
        }

        return $alignments;
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Generated\TableRow>
     */
    private function rows(Table $table): array
    {
        $rows = [];
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            foreach ($group->children as $row) {
                if ($row instanceof TableRow) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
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
