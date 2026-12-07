<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Node;

/**
 * The row and cell fields of the matrix: header roles, spans, cell alignment, cell blocks and header associations.
 *
 * @internal
 */
final class TableCells
{
    private readonly bool $html;

    private readonly bool $markdown;

    public function __construct(
        private readonly TableFindings $findings,
        private readonly TableAttributes $attributes,
        TableTarget $target,
        bool $tableDropped,
    ) {
        $this->html = $target === TableTarget::Html && !$tableDropped;
        $this->markdown = $target === TableTarget::Markdown;
    }

    /**
     * A row whose cells are all header cells or span marks.
     */
    public static function fullHeader(Node $row): bool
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
     * @param \MarkupCarve\Carve\Node $row
     * @param string $path
     * @param bool $firstHeader The row is the one header row the Markdown table keeps.
     * @param int $rowHeads The row-header columns of the body.
     * @param bool $inHead
     * @param array<int, string> $aligns The column alignments the Markdown table writes.
     * @param \MarkupCarve\Carve\Preservation\ColumnCover $covered
     *
     * @return array<int, int> The column of each cell.
     */
    public function row(Node $row, string $path, bool $firstHeader, int $rowHeads, bool $inHead, array $aligns, ColumnCover $covered): array
    {
        $this->attributes->check($row, $path);
        $columns = $this->markerSpans($row, $path, $covered);
        foreach ($row->children ?? [] as $at => $cell) {
            $column = $columns[$at] ?? $at;
            $align = $aligns[$this->markdown ? $at : $column] ?? null;
            $this->cell($cell, $path . '/children/' . $at, $firstHeader, $column < $rowHeads, $inHead, $align);
        }

        return $columns;
    }

    /**
     * Span marks that extend no span are flattened; the columns follow the spans of the rows above unless the row
     * has marks.
     *
     * @param \MarkupCarve\Carve\Node $row
     * @param string $path
     * @param \MarkupCarve\Carve\Preservation\ColumnCover $covered
     *
     * @return array<int, int>
     */
    private function markerSpans(Node $row, string $path, ColumnCover $covered): array
    {
        $cells = array_values($row->children ?? []);
        $marked = false;
        foreach ($cells as $cell) {
            $marked = $marked || isset($cell->f['span']);
        }
        $column = 0;
        $horizontalEnd = 0;
        $columns = [];
        foreach ($cells as $at => $cell) {
            $column = $marked ? $column : $covered->nextFree($column);
            $columns[$at] = $column;
            $span = $cell->f['span'] ?? null;
            if ($span === 'rowspan') {
                if ($covered->covers($column)) {
                    $covered->release($column);
                } else {
                    $this->findings->add($path . '/children/' . $at, TableField::CellSpan, TableReason::Flattened);
                }
            } elseif ($span === 'colspan') {
                if ($column >= $horizontalEnd) {
                    $this->findings->add($path . '/children/' . $at, TableField::CellSpan, TableReason::Flattened);
                }
            } else {
                $horizontalEnd = $column + self::count($cell, 'colspan');
                $covered->cover($column, self::count($cell, 'colspan'), self::count($cell, 'rowspan') - 1);
            }
            $column += $marked ? 1 : self::count($cell, 'colspan');
        }

        return $columns;
    }

    private function cell(Node $cell, string $path, bool $firstHeader, bool $rowHead, bool $inHead, ?string $columnAlign): void
    {
        $marker = isset($cell->f['span']);
        $this->attributes->check($cell, $path, $rowHead, $marker, $inHead);
        foreach ($cell->children ?? [] as $at => $child) {
            $this->attributes->check($child, $path . '/children/' . $at, false, $marker || $child->type === 'cell_paragraph');
        }
        if ($this->html) {
            if ($marker) {
                $this->htmlMarker($cell, $path);
            }

            return;
        }
        $this->structure($cell, $path, $firstHeader, $rowHead, $columnAlign);
        $this->associations($cell, $path);
    }

    /**
     * The HTML writer writes nothing of a span mark.
     */
    private function htmlMarker(Node $cell, string $path): void
    {
        if (self::count($cell, 'colspan') > 1 || self::count($cell, 'rowspan') > 1) {
            $this->findings->add($path, TableField::CellSpan, TableReason::Omitted);
        }
        if (($cell->f['header'] ?? false) === true) {
            $this->findings->add($path, TableField::HeaderRole, TableReason::Omitted);
        }
        foreach (['align', 'valign'] as $key) {
            if (isset($cell->f[$key])) {
                $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
            }
        }
        if (($cell->children ?? []) !== []) {
            $this->findings->add($path, TableField::CellBlocks, TableReason::Omitted);
        }
        $this->associations($cell, $path);
    }

    private function structure(Node $cell, string $path, bool $firstHeader, bool $rowHead, ?string $columnAlign): void
    {
        $lossy = $this->markdown ? TableReason::Conditional : TableReason::Flattened;
        if ((($cell->f['header'] ?? false) === true || $rowHead) && (!$this->markdown || !$firstHeader)) {
            $this->findings->add($path, TableField::HeaderRole, $lossy);
        }
        if (self::count($cell, 'colspan') > 1 || self::count($cell, 'rowspan') > 1) {
            $this->findings->add($path, TableField::CellSpan, TableReason::Flattened);
        }
        $this->alignment($cell, $path, $columnAlign);
        if (self::blocks($cell)) {
            $this->findings->add($path, TableField::CellBlocks, $lossy);
        }
    }

    private function alignment(Node $cell, string $path, ?string $columnAlign): void
    {
        $align = $cell->f['align'] ?? null;
        if ($align !== null && ($this->markdown ? $align !== $columnAlign : $align !== 'left')) {
            $this->findings->add($path, TableField::CellAlignment, $this->markdown ? TableReason::Conditional : TableReason::Omitted);
        }
        if (isset($cell->f['valign'])) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
    }

    private function associations(Node $cell, string $path): void
    {
        if (isset($cell->f['scope'])) {
            $this->findings->add($path, TableField::HeaderAssociation, TableReason::Omitted);
        }
        $ids = $cell->f['headerIds'] ?? null;
        if (is_array($ids) && $ids !== []) {
            $this->findings->add($path, TableField::HeaderAssociation, TableReason::Omitted);
        }
    }

    /**
     * The cell holds more than one text paragraph, or a span mark holds content.
     */
    private static function blocks(Node $cell): bool
    {
        $children = $cell->children ?? [];
        if ($children === []) {
            return false;
        }
        if (isset($cell->f['span']) || count($children) > 1) {
            return true;
        }

        return $children[0]->type !== 'cell_paragraph';
    }

    private static function count(Node $cell, string $key): int
    {
        $value = $cell->f[$key] ?? null;

        return is_int($value) ? $value : 1;
    }
}
