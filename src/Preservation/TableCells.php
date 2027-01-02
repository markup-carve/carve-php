<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;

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
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param string $path
     * @param bool $firstHeader The row is the one header row the Markdown table keeps.
     * @param int $rowHeads The row-header columns of the body.
     * @param bool $inHead
     * @param array<int, string> $aligns The column alignments the Markdown table writes.
     * @param \MarkupCarve\Carve\Preservation\ColumnCover $covered
     * @param list<int> $slots The slot of each cell in the row that Markdown writes.
     *
     * @return array<int, int> The column of each cell.
     */
    public function row(
        TableRow $row,
        string $path,
        bool $firstHeader,
        int $rowHeads,
        bool $inHead,
        array $aligns,
        ColumnCover $covered,
        array $slots,
    ): array {
        $this->attributes->check($row, $path);
        $columns = $this->markerSpans($row, $path, $covered);
        foreach ($this->cells($row) as $at => $cell) {
            $column = $columns[$at] ?? $at;
            $align = $aligns[$this->markdown ? $slots[$at] : $column] ?? null;
            $this->cell($cell, $path . '/children/' . $at, $firstHeader, $column < $rowHeads, $inHead, $align);
        }

        return $columns;
    }

    /**
     * Span marks that extend no span are flattened; the columns follow the spans of the rows above unless the row
     * has marks.
     *
     * @return array<int, int>
     */
    private function markerSpans(TableRow $row, string $path, ColumnCover $covered): array
    {
        $cells = $this->cells($row);
        $marked = false;
        foreach ($cells as $cell) {
            $marked = $marked || $cell->span !== null;
        }
        $column = 0;
        $horizontalEnd = 0;
        $isBelow = false;
        $columns = [];
        foreach ($cells as $at => $cell) {
            $column = $marked ? $column : $covered->nextFree($column);
            $columns[$at] = $column;
            if ($isBelow && $cell->span === TableCellSpan::Colspan && $covered->continues($column)) {
                // C2-B-172: the run behind a `^` holds the other columns of the cell above.
                $covered->release($column++);

                continue;
            }
            $isBelow = $cell->span === TableCellSpan::Rowspan;
            if ($isBelow) {
                if ($covered->covers($column)) {
                    $covered->release($column);
                } else {
                    $this->findings->add($path . '/children/' . $at, TableField::CellSpan, TableReason::Flattened);
                }
            } elseif ($cell->span === TableCellSpan::Colspan) {
                if ($column >= $horizontalEnd) {
                    $this->findings->add($path . '/children/' . $at, TableField::CellSpan, TableReason::Flattened);
                }
            } else {
                $horizontalEnd = $column + $this->count($cell->colspan);
                $covered->cover($column, $this->count($cell->colspan), $this->count($cell->rowspan) - 1);
            }
            $column += $marked ? 1 : $this->count($cell->colspan);
        }

        return $columns;
    }

    private function cell(TableCell $cell, string $path, bool $firstHeader, bool $rowHead, bool $inHead, ?string $columnAlign): void
    {
        $marker = $cell->span !== null;
        $this->attributes->check($cell, $path, $rowHead, $marker, $inHead);
        foreach ($cell->children as $at => $child) {
            $this->attributes->check($child, $path . '/children/' . $at, false, $marker || $child instanceof CellParagraph);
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
    private function htmlMarker(TableCell $cell, string $path): void
    {
        if ($this->count($cell->colspan) > 1 || $this->count($cell->rowspan) > 1) {
            $this->findings->add($path, TableField::CellSpan, TableReason::Omitted);
        }
        if ($cell->header) {
            $this->findings->add($path, TableField::HeaderRole, TableReason::Omitted);
        }
        if ($cell->align !== null) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
        if ($cell->valign !== null) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
        if ($cell->children !== []) {
            $this->findings->add($path, TableField::CellBlocks, TableReason::Omitted);
        }
        $this->associations($cell, $path);
    }

    private function structure(TableCell $cell, string $path, bool $firstHeader, bool $rowHead, ?string $columnAlign): void
    {
        $lossy = $this->markdown ? TableReason::Conditional : TableReason::Flattened;
        if (($cell->header || $rowHead) && (!$this->markdown || !$firstHeader)) {
            $this->findings->add($path, TableField::HeaderRole, $lossy);
        }
        if ($this->count($cell->colspan) > 1 || $this->count($cell->rowspan) > 1) {
            $this->findings->add($path, TableField::CellSpan, TableReason::Flattened);
        }
        $this->alignment($cell, $path, $columnAlign);
        if ($this->blocks($cell)) {
            $this->findings->add($path, TableField::CellBlocks, $lossy);
        }
    }

    private function alignment(TableCell $cell, string $path, ?string $columnAlign): void
    {
        $align = $cell->align?->value;
        if ($align !== null && ($this->markdown ? $align !== $columnAlign : $align !== 'left')) {
            $this->findings->add($path, TableField::CellAlignment, $this->markdown ? TableReason::Conditional : TableReason::Omitted);
        }
        if ($cell->valign !== null) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
    }

    private function associations(TableCell $cell, string $path): void
    {
        if ($cell->scope !== null) {
            $this->findings->add($path, TableField::HeaderAssociation, TableReason::Omitted);
        }
        if ($cell->headerIds !== null && $cell->headerIds !== []) {
            $this->findings->add($path, TableField::HeaderAssociation, TableReason::Omitted);
        }
    }

    /**
     * The cell holds more than one text paragraph, or a span mark holds content.
     */
    private function blocks(TableCell $cell): bool
    {
        $children = $cell->children;
        if ($children === []) {
            return false;
        }
        if ($cell->span !== null || count($children) > 1) {
            return true;
        }

        return !$children[0] instanceof CellParagraph;
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\Node\TableCell>
     */
    private function cells(TableRow $row): array
    {
        return array_filter($row->children, static fn (object $cell): bool => $cell instanceof TableCell);
    }

    private function count(?int $value): int
    {
        return $value ?? 1;
    }
}
