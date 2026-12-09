<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * One walk of `SpanMarks::of()` over the rows of a table: the cells of each changed row and the cells whose row span
 * has no spelling (C2-W-145).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SpanMarksWalk
{
    /**
     * @var array<string, array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>>
     */
    public array $rows = [];

    /**
     * @var array<string>
     */
    public array $unspelled = [];

    /**
     * The row span from above that holds each column of the group: the path of its cell, the rows it still takes,
     * its width.
     *
     * @var array<int, array{0: string, 1: int, 2: int}>
     */
    private array $pending = [];

    /**
     * The cells of the row being walked, with the marks added.
     *
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>
     */
    private array $out = [];

    private int $column = 0;

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return bool
     */
    public function implicit(Node|array $node): bool
    {
        $read = $this->read;
        foreach ($read->childList($node) as $group) {
            foreach ($read->is($group, NodeType::Comment) ? [] : $read->childList($group) as $row) {
                foreach ($read->is($row, NodeType::TableRow) ? $read->childList($row) : [] as $cell) {
                    if (($read->colspan($cell) ?? 1) > 1 || ($read->rowspan($cell) ?? 1) > 1) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     *
     * @return void
     */
    public function table(Node|array $node, string $path): void
    {
        foreach ($this->read->childList($node) as $g => $group) {
            if ($this->read->is($group, NodeType::Comment)) {
                continue;
            }
            $this->group($group, $path . '/children/' . $g);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $group
     * @param string $path
     *
     * @return void
     */
    private function group(Node|array $group, string $path): void
    {
        $this->pending = [];
        foreach ($this->read->childList($group) as $r => $row) {
            if (!$this->read->is($row, NodeType::TableRow)) {
                continue;
            }
            $rowPath = $path . '/children/' . $r;
            $cells = $this->row($row, $rowPath);
            if ($cells !== null) {
                $this->rows[$rowPath] = $cells;
            }
        }
        // A row span that reaches past the last row of its group has no row for its marks.
        foreach ($this->pending as [$at, $left]) {
            if ($left > 0) {
                $this->addUnspelled($at);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $row
     * @param string $path
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>|null The cells with the
     *   marks added, or null when none was added.
     */
    private function row(Node|array $row, string $path): ?array
    {
        $read = $this->read;
        $this->out = [];
        $this->column = 0;
        $changed = false;
        $children = $read->childList($row);
        $cells = array_values($children);
        $keys = array_keys($children);
        foreach ($cells as $n => $cell) {
            $changed = $this->takePending($cell) || $changed;
            $at = $path . '/children/' . $keys[$n];
            $this->out[] = [$cell, $at];
            if ($read->span($cell) === 'rowspan' && isset($this->pending[$this->column])) {
                $this->pending[$this->column][1]--;
            }
            $colspan = $read->colspan($cell) ?? 1;
            $missing = $this->addColumns($cells, $n, $colspan, $at);
            $changed = $changed || $missing > 0;
            $rowspan = $read->rowspan($cell) ?? 1;
            if ($rowspan > 1) {
                $this->pending[$this->column] = [$at, $rowspan - 1, $colspan];
            }
            $this->column += 1 + $missing;
        }
        $changed = $this->takePending(null) || $changed;
        // A row span that no cell of this row reaches has no place in it.
        foreach ($this->pending as $start => $held) {
            if ($start >= $this->column && $held[1] > 0) {
                $this->pending[$start][1]--;
                $this->addUnspelled($held[0]);
            }
        }

        return $changed ? $this->out : null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $cells
     * @param int $n
     * @param int $colspan
     * @param string $at The path of the cell.
     *
     * @return int
     */
    private function addColumns(array $cells, int $n, int $colspan, string $at): int
    {
        if ($this->read->has($cells[$n], 'span')) {
            return 0;
        }
        $missing = $colspan - 1 - $this->markedColumns($cells, $n, $colspan);
        for ($k = 0; $k < $missing; $k++) {
            $this->out[] = [$this->read->spanMark('colspan'), $at];
        }

        return $missing;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $cells
     * @param int $at
     * @param int $colspan
     *
     * @return int
     */
    private function markedColumns(array $cells, int $at, int $colspan): int
    {
        $held = 0;
        while ($held < $colspan - 1 && $this->read->span($cells[$at + 1 + $held] ?? null) === 'colspan') {
            $held++;
        }

        return $held;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $next
     *
     * @return bool Whether a mark was added.
     */
    private function takePending(Node|array|null $next): bool
    {
        $added = false;
        // A `^` the tree holds at the column is the mark of its row, so none is added.
        while (isset($this->pending[$this->column]) && $this->pending[$this->column][1] > 0 && $this->read->span($next) !== 'rowspan') {
            [$at, , $width] = $this->pending[$this->column];
            // A `^` below a cell of more than one column joins nothing, so that row span stays unspelled.
            if ($width === 1) {
                $this->out[] = [$this->read->spanMark('rowspan'), $at];
                $added = true;
            } else {
                $this->addUnspelled($at);
            }
            $this->pending[$this->column][1]--;
            $this->column += $width;
        }

        return $added;
    }

    private function addUnspelled(string $at): void
    {
        if (!in_array($at, $this->unspelled, true)) {
            $this->unspelled[] = $at;
        }
    }
}
