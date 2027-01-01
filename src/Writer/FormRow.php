<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterBlocks as BlockSpelling;

/**
 * A table row with the content of its cells in their `CellForms`.
 *
 * @internal
 */
final readonly class FormRow
{
    /**
     * The fields of a cell that its source writes beside the content and the marks of a span.
     *
     * @var array<string>
     */
    private const MARKS = ['align', 'valign', 'attrs'];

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
     * Whether each cell of the row that is no mark of a span is a header cell.
     */
    public function isHeader(): bool
    {
        foreach ($this->row->children as $cell) {
            if ($cell instanceof TableCell && !$cell->header && $cell->span === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The path of the content of a cell.
     */
    public function contentPath(int $cell): string
    {
        return $this->path . '/children/' . $cell . '/children/0';
    }

    /**
     * The span that a cell only marks, null for a cell of its own.
     */
    public function mark(int $cell): ?TableCellSpan
    {
        $node = $this->row->children[$cell] ?? null;

        return $node instanceof TableCell ? $node->span : null;
    }

    /**
     * Whether a cell is a mark that `$read` does not hold there.
     */
    public function lacksMark(int $cell, self $read): bool
    {
        return $this->mark($cell) !== null && $this->mark($cell) !== $read->mark($cell);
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
     * Whether the line of the row is its cells and span marks between bare pipes.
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

    public function marksRowSpan(): bool
    {
        foreach (array_keys($this->row->children) as $at) {
            if ($this->mark($at) === TableCellSpan::Rowspan) {
                return true;
            }
        }

        return false;
    }

    /**
     * The row without the counts of the row spans that start in it.
     */
    public function alone(NodeRead $read): self
    {
        $cells = [];
        foreach ($read->childList($this->row) as $cell) {
            $cells[] = $cell instanceof TableCell && $cell->rowspan !== null ? $cell->withRowspan(null) : $cell;
        }

        return new self($read->withChildren($this->row, $cells), $this->path, $this->cells, $this->line);
    }

    /**
     * A row of as many empty cells.
     */
    public function above(): self
    {
        $cells = array_map(static fn (): TableCell => new TableCell([], false), $this->row->children);

        return new self(new TableRow($cells), '', array_fill(0, count($cells), []));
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
            if ($this->mark($at) !== $other->mark($at) || !$prints->same($cell, $other->cells[$at] ?? [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether two rows have the same cells where a span mark that joins nothing counts as the text it reads as.
     */
    public function spells(self $other, CellPrints $prints): bool
    {
        if (count($this->cells) !== count($other->cells)) {
            return false;
        }
        foreach ($this->cells as $at => $cell) {
            $mark = $this->markText($at);
            if ($mark !== $other->markText($at) || ($mark === null && !$prints->same($cell, $other->cells[$at] ?? []))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The source of a cell that is a span mark or the text of one.
     */
    private function markText(int $cell): ?string
    {
        $mark = $this->mark($cell);
        if ($mark !== null) {
            return $mark === TableCellSpan::Colspan ? BlockSpelling::COLSPAN : BlockSpelling::ROWSPAN;
        }
        $items = array_values($this->cells[$cell] ?? []);
        $node = count($items) === 1 ? $items[0]->node : null;
        $isMark = $node instanceof Text && in_array($node->value, [BlockSpelling::COLSPAN, BlockSpelling::ROWSPAN], true);

        return $isMark ? $node->value : null;
    }

    public function node(NodeRead $read, CellPrints $prints): TableRow
    {
        $cells = $read->childList($this->row);
        foreach ($this->cells as $at => $items) {
            if (($cells[$at] ?? null) instanceof TableCell && $this->mark($at) === null) {
                $cells[$at] = $read->withChildren($cells[$at], [$prints->paragraph($items)]);
            }
        }

        return $read->withChildren($this->row, $cells);
    }
}
