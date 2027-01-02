<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;

/**
 * C2-L-020: the fragments that the cells of a pipe table hold below the rows they span, which are written below those rows.
 *
 * @internal
 */
final class CoveredRows
{
    /**
     * The cells and the recorded number of continuation rows of each row, or null before the first use.
     *
     * @var list<array{list<\MarkupCarve\Carve\Ast\Node>, int}>|null
     */
    private ?array $rows = null;

    private int $row = -1;

    /**
     * The fragments of each cell of the row being written, as row, line, column and text.
     *
     * @var array<int, list<array{int, int, int, string}>>
     */
    private array $written = [];

    /**
     * The text by row, line and column.
     *
     * @var array<int, array<int, array<int, string>>>
     */
    private array $fragments = [];

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Ast\Node $table
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\SpanMarks|null $spans
     * @param bool $joins Whether the fragments are written in the row of their cell.
     */
    public function __construct(
        private readonly State $w,
        private readonly Node $table,
        private readonly string $path,
        private readonly ?SpanMarks $spans,
        private readonly bool $joins = false,
    ) {
    }

    public function enterRow(): void
    {
        $this->row++;
        $this->written = [];
    }

    /**
     * Whether the cell at `$column` spans down to the row `$offset` below, which has the continuation row `$line`, and
     * covers there the column `$covered` of its own.
     */
    public function holds(int $offset, int $line, int $column, int $covered): bool
    {
        if ($this->joins || $offset < 1) {
            return false;
        }
        $this->rows ??= $this->rows();
        [$cells, $below] = $this->rows[$this->row + $offset] ?? [[], 0];

        if ($line > $below || $this->w->read->span($cells[$column + $covered] ?? null) === null) {
            return false;
        }
        for ($row = $this->row + 1; $row <= $this->row + $offset; $row++) {
            if ($this->w->read->span($this->rows[$row][0][$column] ?? null) !== 'rowspan') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param int $cell
     * @param list<array{int, int, int, string}> $fragments By the number of rows below, the line and the covered column.
     */
    public function write(int $cell, array $fragments): void
    {
        unset($this->written[$cell]);
        if ($fragments !== []) {
            $this->written[$cell] = $fragments;
        }
    }

    /**
     * Ends the row: its lines with the fragments of the cells above, or null where one splits otherwise then (C2-B-169).
     *
     * @param array<\MarkupCarve\Carve\Writer\TableLine> $lines
     *
     * @return array<\MarkupCarve\Carve\Writer\TableLine>|null
     */
    public function leaveRow(array $lines): ?array
    {
        foreach ($this->written as $cell => $fragments) {
            foreach ($fragments as [$offset, $line, $column, $text]) {
                $this->fragments[$this->row + $offset][$line][$cell + $column] = $text;
            }
        }
        $fragments = $this->fragments[$this->row] ?? [];
        unset($this->fragments[$this->row]);
        foreach ($fragments as $at => $texts) {
            $segments = $lines[$at]->segments;
            foreach ($texts as $column => $text) {
                $segments[$column] = $text === '' ? ' ' : ' ' . $text . ' ';
            }
            $lines[$at] = new TableLine(Shape::CONTINUE, $segments);
            if ($lines[$at]->splitsOtherwise()) {
                return null;
            }
        }

        return $lines;
    }

    /**
     * @return list<array{list<\MarkupCarve\Carve\Ast\Node>, int}>
     */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->w->read->childList($this->table) as $g => $group) {
            foreach ($this->w->read->childList($group) as $at => $row) {
                if ($row instanceof TableRow) {
                    $path = $this->path . '/children/' . $g . '/children/' . $at;
                    $marked = $this->spans?->rows[$path] ?? null;
                    $cells = $marked === null ? $this->w->read->childList($row) : array_column($marked, 0);
                    $rows[] = [array_values($cells), $this->w->entry($path)->continuationLines ?? 0];
                }
            }
        }

        return $rows;
    }
}
