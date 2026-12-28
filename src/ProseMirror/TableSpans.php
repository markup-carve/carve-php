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
     * @var array<int, int>
     */
    private array $cut = [];

    /**
     * The columns that loaded marks give each cell of the row.
     *
     * @var list<int>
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
     * @param int $row
     * @param bool $bare
     * @param bool $header
     * @param bool $newGroup
     * @param mixed $pattern The marks that `restore()` puts back into the row.
     */
    public function start(int $row, bool $bare, bool $header, bool $newGroup, mixed $pattern): void
    {
        $this->marked = is_array($pattern) ? $this->marked($pattern) : [];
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
        while (($this->below[$this->column] ?? 0) > $this->row || ($this->cut[$this->column] ?? 0) > $this->row) {
            if (($this->below[$this->column] ?? 0) <= $this->row) {
                $empty = ['type' => 'cell_paragraph', 'children' => []];
                $cells[] = ['type' => 'table_cell', 'header' => $this->header, 'children' => [$empty]];
            } elseif (!$this->bare) {
                $cells[] = ['type' => 'table_cell', 'header' => false, 'span' => 'rowspan', 'children' => []];
            }
            $this->column++;
        }
        $this->width = max($this->width, $this->column);
    }

    /**
     * The `columns` of the table, filled up to the written width. A count above the limit keeps the listed ones, and
     * the writer reports them.
     *
     * @return array<int, mixed>
     */
    public function columns(mixed $listed): array
    {
        $columns = is_array($listed) ? array_values($listed) : [];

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
        // C2-W-145: the writer limits and reports a count that no marks give, so such a cell gets none here.
        $colspan = min($count, max(NodeRead::WRITTEN_COLSPAN, $this->marked[$this->cell++] ?? 1));
        $marks = !$this->bare && $colspan === $count;
        $this->limited = $this->limited || $colspan < $count;
        $full = Kit::spanCount($attrs['rowspan'] ?? null);
        $rowspan = $colspan > 1 && !$this->bare ? 1 : min($full, $left);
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
     */
    public function sameCells(array $cells, array $row): bool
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
                ($counts[$at] ?? null) !== $size || ($headers[$at] ?? null) !== (($cell['type'] ?? null) === 'tableHeader')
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
     * @param array<mixed> $pattern
     *
     * @return list<int>
     */
    private function marked(array $pattern): array
    {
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
