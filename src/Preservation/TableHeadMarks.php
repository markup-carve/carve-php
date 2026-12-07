<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\TableGrid;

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

    public function __construct(Node $table)
    {
        $grid = TableGrid::of($table, false);
        $align = [];
        $valign = [];
        foreach ($grid->rows as [$row, $group]) {
            if ($group->type !== 'table_head') {
                continue;
            }
            foreach ($row->children ?? [] as $cell) {
                $column = $grid->column[spl_object_id($cell)] ?? 0;
                $mark = $cell->f['align'] ?? null;
                if (is_string($mark)) {
                    $align[$column] = $mark;
                }
                $mark = $cell->f['valign'] ?? null;
                if (is_string($mark)) {
                    $valign[$column] = $mark;
                }
            }
        }

        $this->align = $align;
        $this->valign = $valign;
    }

    /**
     * A row whose cells are all header cells or span marks.
     */
    public function fullHeader(Node $row): bool
    {
        $cells = $row->children ?? [];
        foreach ($cells as $cell) {
            if (($cell->f['header'] ?? false) !== true && !isset($cell->f['span'])) {
                return false;
            }
        }

        return $cells !== [];
    }

    /**
     * The delimiter-row alignments of a Markdown table: the head marks and column alignments, and below a row that is
     * not a header row, the first cell alignment of each column.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return array<int, string>
     */
    public function markdownAlignments(Node $table): array
    {
        $rows = $this->rows($table);
        $alignments = $this->columnAlignments($table);
        if ($rows !== [] && $this->fullHeader($rows[0])) {
            return $alignments;
        }
        foreach ($rows as $row) {
            foreach (array_values($row->children ?? []) as $at => $cell) {
                $align = $cell->f['align'] ?? null;
                if (!isset($alignments[$at]) && is_string($align)) {
                    $alignments[$at] = $align;
                }
            }
        }

        return $alignments;
    }

    /**
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function rows(Node $table): array
    {
        $rows = [];
        foreach ($table->children ?? [] as $group) {
            if ($group->type === 'comment') {
                continue;
            }
            foreach ($group->children ?? [] as $row) {
                if ($row->type === 'table_row') {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * Per column, its head mark, else its own or resolved alignment.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return array<int, string>
     */
    private function columnAlignments(Node $table): array
    {
        $fromHead = $this->align;
        $alignments = [];
        $columns = $table->f['columns'] ?? [];
        foreach (is_array($columns) ? array_values($columns) : [] as $at => $column) {
            $own = $column instanceof Node ? $column->f['align'] ?? $column->f['resolvedAlign'] ?? null : null;
            $align = $fromHead[$at] ?? $own;
            if (is_string($align)) {
                $alignments[$at] = $align;
            }
        }

        return $alignments;
    }
}
