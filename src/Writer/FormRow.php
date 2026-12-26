<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * A table row with the content of its cells in their `CellForms`.
 *
 * @internal
 */
final readonly class FormRow
{
    /**
     * The fields of a cell that its source writes beside the content.
     *
     * @var array<string>
     */
    private const MARKS = ['align', 'valign', 'span', 'colspan', 'rowspan', 'attrs'];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param string $path
     * @param array<int, array<\MarkupCarve\Carve\Writer\CellItem>> $cells
     * @param string|null $line A source line that is known to read as these cells.
     */
    public function __construct(public TableRow $row, public string $path, public array $cells, public ?string $line = null)
    {
    }

    /**
     * The path of the content of a cell.
     */
    public function contentPath(int $cell): string
    {
        return $this->path . '/children/' . $cell . '/children/0';
    }

    /**
     * @param array<int, array<\MarkupCarve\Carve\Writer\CellItem>> $cells
     * @param string|null $line
     */
    public function withCells(array $cells, ?string $line = null): self
    {
        return new self($this->row, $this->path, $cells, $line);
    }

    /**
     * Whether the line of the row is its cells between bare pipes.
     */
    public function isBare(NodeRead $read): bool
    {
        if ($read->has($this->row, 'attrs')) {
            return false;
        }
        foreach ($read->childList($this->row) as $cell) {
            if (!$cell instanceof TableCell || $cell->header || $read->hasAny($cell, self::MARKS)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a cell of the row spans columns or rows, or is the mark of such a span.
     */
    public function hasSpan(NodeRead $read): bool
    {
        foreach ($read->childList($this->row) as $cell) {
            if ($read->hasAny($cell, ['span', 'colspan', 'rowspan'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The number of rows that the tallest cell of the row reaches over.
     */
    public function height(NodeRead $read): int
    {
        $height = 1;
        foreach ($read->childList($this->row) as $cell) {
            $height = max($height, $read->int($cell, 'rowspan') ?? 1);
        }

        return $height;
    }

    /**
     * The row without the cells that mark a span, where `$count` cells are left then.
     */
    public function withoutMarks(NodeRead $read, int $count): self
    {
        if (count($this->cells) <= $count) {
            return $this;
        }
        $cells = [];
        foreach ($read->childList($this->row) as $at => $cell) {
            if (isset($this->cells[$at]) && !$read->has($cell, 'span')) {
                $cells[] = $this->cells[$at];
            }
        }

        return count($cells) === $count ? $this->withCells($cells) : $this;
    }

    /**
     * Whether two rows have the same cells, by the fields that tree equality compares.
     */
    public function equals(self $other, CellPrints $prints): bool
    {
        if (count($this->cells) !== count($other->cells)) {
            return false;
        }
        foreach ($this->cells as $at => $cell) {
            if (!$prints->same($cell, $other->cells[$at] ?? [])) {
                return false;
            }
        }

        return true;
    }

    public function node(NodeRead $read, CellPrints $prints): TableRow
    {
        $cells = $read->childList($this->row);
        foreach ($this->cells as $at => $items) {
            if (($cells[$at] ?? null) instanceof TableCell) {
                $cells[$at] = $read->withChildren($cells[$at], [$prints->paragraph($items)]);
            }
        }

        return $read->withChildren($this->row, $cells);
    }
}
