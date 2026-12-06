<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Node;

/**
 * C2-B-213: the alignment each column takes from the head, and the alignments a Markdown table writes.
 *
 * @internal
 */
final class TableHeadMarks
{
    /**
     * The mark of the last head cell that starts in each column and has one.
     *
     * @param \MarkupCarve\Carve\Node $table
     * @param string $field `align` or `valign`.
     *
     * @return array<int, string>
     */
    public static function of(Node $table, string $field): array
    {
        $marks = [];
        foreach ($table->children ?? [] as $group) {
            if ($group->type !== 'table_head') {
                continue;
            }
            $covered = new ColumnCover();
            foreach ($group->children ?? [] as $row) {
                if ($row->type === 'table_row') {
                    $marks = self::row($row, $field, $covered) + $marks;
                }
            }
        }

        return $marks;
    }

    /**
     * The delimiter-row alignments of a Markdown table: the head marks and column alignments, and below a row that is
     * not a header row, the first cell alignment of each column.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return array<int, string>
     */
    public static function markdownAlignments(Node $table): array
    {
        $rows = self::rows($table);
        $alignments = self::columnAlignments($table);
        if ($rows !== [] && TableCells::fullHeader($rows[0])) {
            return $alignments;
        }
        foreach ($rows as $row) {
            foreach ($row->children ?? [] as $at => $cell) {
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
    private static function rows(Node $table): array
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
    private static function columnAlignments(Node $table): array
    {
        $fromHead = self::of($table, 'align');
        $alignments = [];
        $columns = $table->f['columns'] ?? [];
        foreach (is_array($columns) ? $columns : [] as $at => $column) {
            $own = $column instanceof Node ? $column->f['align'] ?? $column->f['resolvedAlign'] ?? null : null;
            $align = $fromHead[$at] ?? $own;
            if (is_string($align)) {
                $alignments[$at] = $align;
            }
        }

        return $alignments;
    }

    /**
     * The marks of one head row, by column.
     *
     * @param \MarkupCarve\Carve\Node $row
     * @param string $field
     * @param \MarkupCarve\Carve\Preservation\ColumnCover $covered
     *
     * @return array<int, string>
     */
    private static function row(Node $row, string $field, ColumnCover $covered): array
    {
        $marks = [];
        $cells = $row->children ?? [];
        $marked = false;
        foreach ($cells as $cell) {
            $marked = $marked || isset($cell->f['span']);
        }
        $column = 0;
        foreach ($cells as $cell) {
            $column = $marked ? $column : $covered->nextFree($column);
            $mark = $cell->f[$field] ?? null;
            if (is_string($mark)) {
                $marks[$column] = $mark;
            }
            $colspan = is_int($cell->f['colspan'] ?? null) ? $cell->f['colspan'] : 1;
            if (!$marked) {
                $covered->cover($column, $colspan, (is_int($cell->f['rowspan'] ?? null) ? $cell->f['rowspan'] : 1) - 1);
            }
            $column += $marked ? 1 : $colspan;
        }

        return $marks;
    }
}
