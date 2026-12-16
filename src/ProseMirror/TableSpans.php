<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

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

    private int $column = 0;

    private int $row = 0;

    private bool $bare = false;

    private bool $header = false;

    public function start(int $row, bool $bare, bool $header, bool $newGroup): void
    {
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
    public function covered(array &$cells): int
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

        return $this->column;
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
        $colspan = Kit::spanCount($attrs['colspan'] ?? null);
        $full = Kit::spanCount($attrs['rowspan'] ?? null);
        $rowspan = $colspan > 1 && !$this->bare ? 1 : min($full, $left);
        if ($colspan > 1) {
            $cell['colspan'] = $colspan;
        }
        if ($rowspan > 1) {
            $cell['rowspan'] = $rowspan;
        }
        $cells[] = $cell;
        for ($offset = 0; $offset < $colspan; $offset++) {
            if (!$this->bare && $offset > 0) {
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
