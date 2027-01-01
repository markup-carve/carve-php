<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Writer\NodeRead;

/**
 * @phpstan-import-type EditorAttributes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class TableSpans
{
    /**
     * @var array<int, int>
     */
    private array $below = [];

    /**
     * The columns behind the first one of a cell in `$below` (C2-B-172).
     *
     * @var array<int, bool>
     */
    private array $behind = [];

    /**
     * @var array<int, int>
     */
    private array $cut = [];

    /**
     * The columns that loaded marks give each cell, by row.
     *
     * @var array<int, list<int>>
     */
    private array $marked = [];

    private int $cell = 0;

    private int $column = 0;

    private int $width = 0;

    private bool $limited = false;

    private int $row = 0;

    private bool $bare = false;

    private bool $header = false;

    /**
     * @param bool $countsOnly Whether the counts stand without marks, which could not line up beside a cell that has none
     *     for its count.
     */
    public function __construct(private bool $countsOnly = false)
    {
    }

    /**
     * C2-W-145: finds the counts above the limit, which the writer limits and reports. Loaded marks give a count of any
     * size while the spans of the table are the loaded ones.
     *
     * @param array<int, array{carve: EditorAttributes, cells: array<int, EditorNode>}> $rows
     * @param bool $sameRows
     *
     * @return bool Whether loaded marks can be put back.
     */
    public function limit(array $rows, bool $sameRows): bool
    {
        if (!$this->isWide($rows)) {
            return $sameRows && !$this->countsOnly;
        }
        $loaded = $spans = $sameRows;
        foreach ($rows as $row) {
            $spans = $spans && $this->sameCells($row['cells'], $row['carve'], false);
            $loaded = $loaded && $this->sameCells($row['cells'], $row['carve']);
        }
        foreach ($rows as $index => $row) {
            $this->marked[$index] = $spans ? $this->marked($row['carve']) : [];
            foreach ($row['cells'] as $at => $cell) {
                $count = Kit::spanCount(Kit::map($cell['attrs'] ?? null)['colspan'] ?? null);
                $this->limited = $this->limited || $count > $this->written($count, $index, $at);
            }
        }
        $this->countsOnly = $this->countsOnly || ($this->limited && !$loaded);

        return $sameRows && !$this->countsOnly;
    }

    /**
     * Whether a cell has a count above the limit, whatever gives it.
     *
     * @param array<int, array{cells: array<int, EditorNode>}> $rows
     */
    private function isWide(array $rows): bool
    {
        foreach ($rows as $row) {
            foreach ($row['cells'] as $cell) {
                $attrs = $cell['attrs'] ?? null;
                if (is_array($attrs) && ($attrs['colspan'] ?? 1) > NodeRead::WRITTEN_COLSPAN) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The columns the cell at `$at` is written with.
     */
    private function written(int $colspan, int $row, int $at): int
    {
        return min($colspan, max(NodeRead::WRITTEN_COLSPAN, $this->marked[$row][$at] ?? 1));
    }

    public function start(int $row, bool $bare, bool $header, bool $newGroup): void
    {
        $this->cell = 0;
        $this->row = $row;
        $this->bare = $bare;
        $this->header = $header;
        $this->column = 0;
        if ($newGroup) {
            $this->below = [];
        }
    }

    /**
     * @param array<int, EditorNode> $cells
     */
    public function covered(array &$cells): void
    {
        $first = $this->column;
        while (($this->below[$this->column] ?? 0) > $this->row || ($this->cut[$this->column] ?? 0) > $this->row) {
            $isBehind = $this->behind[$this->column] ?? false;
            // A cell of this row over the first column of a span from above leaves the other columns without a mark.
            if (($this->below[$this->column] ?? 0) <= $this->row || ($isBehind && $first === $this->column)) {
                $empty = ['type' => 'cell_paragraph', 'children' => []];
                $cells[] = ['type' => 'table_cell', 'header' => $this->header, 'children' => [$empty]];
            } elseif (!$this->bare && !$this->countsOnly) {
                $cells[] = ['type' => 'table_cell', 'header' => false, 'span' => $isBehind ? 'colspan' : 'rowspan', 'children' => []];
            }
            $this->column++;
        }
        $this->width = max($this->width, $this->column);
    }

    /**
     * The `columns` of the table, filled up to the written width. A count above the limit keeps the listed ones, and
     * the writer reports them.
     *
     * @param array<int, EditorNode> $columns
     *
     * @return array<int, EditorNode>
     */
    public function columns(array $columns): array
    {
        return array_pad(
            $this->limited ? $columns : array_slice($columns, 0, $this->width),
            $this->width,
            ['type' => 'table_column'],
        );
    }

    /**
     * @param array<int, EditorNode> $cells
     * @param array<string, mixed> $cell
     * @param array<string, mixed> $attrs
     * @param int $left
     */
    public function append(array &$cells, array $cell, array $attrs, int $left): void
    {
        $this->covered($cells);
        $count = Kit::spanCount($attrs['colspan'] ?? null);
        $colspan = $count > NodeRead::WRITTEN_COLSPAN ? $this->written($count, $this->row, $this->cell) : $count;
        $this->cell++;
        $marks = !$this->bare && !$this->countsOnly;
        $full = Kit::spanCount($attrs['rowspan'] ?? null);
        $rowspan = min($full, $left);
        if ($colspan > 1) {
            $cell['colspan'] = $count;
        }
        if ($rowspan > 1) {
            $cell['rowspan'] = $rowspan;
        }
        $cells[] = $cell;
        for ($offset = 0; $offset < $colspan; $offset++) {
            if ($marks && $offset > 0) {
                $cells[] = ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []];
            }
            if ($rowspan > 1) {
                $this->below[$this->column] = $this->row + $rowspan;
                $this->behind[$this->column] = $offset > 0;
            }
            if (!$this->bare && $full > $rowspan) {
                $this->cut[$this->column] = $this->row + $full;
            }
            $this->column++;
        }
    }

    /**
     * @param array<array{section: int}> $rows
     * @param int $index
     */
    public function groupEnd(array $rows, int $index): int
    {
        $section = $rows[$index]['section'];
        while (($rows[$index]['section'] ?? null) === $section) {
            $index++;
        }

        return $index;
    }

    /**
     * @param array<array{carve: EditorAttributes}> $rows
     * @param array<string, mixed> $table
     */
    public function sameRows(array $rows, array $table): bool
    {
        $sections = $table['$rowSections'] ?? null;
        if (count($rows) !== ($table['$rowCount'] ?? null) || !is_array($sections)) {
            return false;
        }
        foreach ($rows as $at => $row) {
            $fields = $row['carve'];
            if (($fields['$rowIndex'] ?? null) !== $at || ($fields['$section'] ?? null) !== ($sections[$at] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, EditorNode> $cells
     * @param array<string, mixed> $row
     * @param bool $withHeaders Whether a cell that became a header cell, or stopped being one, counts as a change.
     */
    public function sameCells(array $cells, array $row, bool $withHeaders = true): bool
    {
        $counts = $row['$spanCounts'] ?? null;
        $headers = $row['$spanHeaders'] ?? null;
        if (!is_array($counts)) {
            return true;
        }
        if (count($counts) !== count($cells) || !is_array($headers)) {
            return false;
        }
        foreach ($cells as $at => $cell) {
            $attrs = Kit::map($cell['attrs'] ?? null);
            $size = [Kit::spanCount($attrs['colspan'] ?? null), Kit::spanCount($attrs['rowspan'] ?? null)];
            if (
                ($counts[$at] ?? null) !== $size
                || ($withHeaders && ($headers[$at] ?? null) !== (($cell['type'] ?? null) === 'tableHeader'))
                || (Kit::carveOf($cell)['$cellIndex'] ?? null) !== $at
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The columns that the marks of a loaded row give each of its cells.
     *
     * @phpstan-param EditorAttributes $row
     *
     * @param array<string, scalar|EditorNode|null> $row
     *
     * @return list<int>
     */
    public function marked(array $row): array
    {
        $pattern = $row['$spanPattern'] ?? null;
        if (!is_array($pattern)) {
            return [];
        }
        $columns = [];
        $count = 0;
        $run = false;
        foreach ($pattern as $span) {
            if ($span === null) {
                if ($count > 0) {
                    $columns[] = $count;
                }
                $count = 1;
            } elseif ($span === 'colspan' && $run) {
                $count++;
            }
            $run = $span === null || ($span === 'colspan' && $run);
        }
        if ($count > 0) {
            $columns[] = $count;
        }

        return $columns;
    }

    /**
     * @param array<int, EditorNode> $cells
     * @param mixed $pattern
     *
     * @return array<int, EditorNode>
     */
    public function restore(array $cells, mixed $pattern): array
    {
        if (!is_array($pattern)) {
            return $cells;
        }
        $out = [];
        $at = 0;
        foreach ($pattern as $span) {
            if ($span === null && isset($cells[$at])) {
                $out[] = $cells[$at++];
            } elseif ($span === 'colspan' || $span === 'rowspan') {
                $out[] = ['type' => 'table_cell', 'header' => false, 'span' => $span, 'children' => []];
            } else {
                return $cells;
            }
        }

        return $at === count($cells) ? $out : $cells;
    }
}
