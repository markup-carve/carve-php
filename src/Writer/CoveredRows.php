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
     * The cells, the recorded number of continuation rows and the group of each row, or null before the first use.
     *
     * @var list<array{list<\MarkupCarve\Carve\Ast\Node>, int, int}>|null
     */
    private ?array $rows = null;

    private int $row = -1;

    /**
     * How many rows below the one being written the cell at each column is known to span.
     *
     * @var array<int, int>
     */
    private array $depths = [];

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
        $this->depths = [];
    }

    /**
     * Whether the cell of `$width` columns at `$column` spans down to the row `$offset` below, which has the
     * continuation row `$line`.
     */
    public function holds(int $offset, int $line, int $column, int $width): bool
    {
        if ($this->joins || $offset < 1) {
            return false;
        }
        $this->rows ??= $this->rows();
        if ($line > ($this->rows[$this->row + $offset][1] ?? 0)) {
            return false;
        }
        // The rows a fragment above has checked stay checked, so a tall cell takes one pass.
        $depth = $this->depths[$column] ?? 0;
        while ($depth < $offset && $this->joinsBelow($column, $width, $depth + 1)) {
            $depth++;
        }
        $this->depths[$column] = $depth;

        return $depth >= $offset;
    }

    /**
     * C2-B-172: the `^` and the run of `<` behind it cover exactly the columns of the cell, in its own group.
     */
    private function joinsBelow(int $column, int $width, int $offset): bool
    {
        [$cells, , $group] = $this->rows[$this->row + $offset] ?? [[], 0, -1];
        $read = $this->w->read;
        if ($group !== ($this->rows[$this->row][2] ?? null) || $read->span($cells[$column] ?? null) !== 'rowspan') {
            return false;
        }
        $end = $column + $width;
        for ($at = $column + 1; $at < $end; $at++) {
            if ($read->span($cells[$at] ?? null) !== 'colspan') {
                return false;
            }
        }

        return $width === 1 || $read->span($cells[$end] ?? null) !== 'colspan';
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
     * @return list<array{list<\MarkupCarve\Carve\Ast\Node>, int, int}>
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
                    $rows[] = [array_values($cells), $this->w->entry($path)->continuationLines ?? 0, (int)$g];
                }
            }
        }

        return $rows;
    }
}
