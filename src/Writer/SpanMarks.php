<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-145: a span count that no mark cell covers, as an import or a bridge gives it (C2-A-093), is written with the
 * marks a parse reads back as that count. The rows are written from cells with the marks added; an added mark keeps
 * the path of its covering cell, so a loss names the supplied tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SpanMarks
{
    /**
     * @param array<string, array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>> $rows The cells
     *   of each changed row, by row path.
     * @param array<string> $unspelled The paths of the cells whose row span has no spelling.
     */
    private function __construct(public readonly array $rows, public readonly array $unspelled)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     *
     * @return self|null
     */
    public static function of(NodeRead $read, Node|array $node, string $path): ?self
    {
        if (!self::implicit($read, $node)) {
            return null;
        }
        $rows = [];
        $unspelled = [];
        foreach ($read->childList($node) as $g => $group) {
            if ($read->is($group, NodeType::Comment)) {
                continue;
            }
            self::group($read, $group, $path . '/children/' . $g, $rows, $unspelled);
        }

        return new self($rows, $unspelled);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return bool
     */
    private static function implicit(NodeRead $read, Node|array $node): bool
    {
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
     * @param string $span
     *
     * @return array<mixed>
     */
    private static function mark(string $span): array
    {
        return ['type' => NodeType::TableCell, 'header' => false, 'span' => $span, 'children' => []];
    }

    /**
     * The cells of each row of one group with the marks of its counts, by the column counting of C2-B-172.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $group
     * @param string $path
     * @param array<string, array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>> $rows
     * @param array<string> $unspelled
     *
     * @return void
     */
    private static function group(NodeRead $read, Node|array $group, string $path, array &$rows, array &$unspelled): void
    {
        // The row span from above that holds each column: the path of its cell, the rows it still takes, its width.
        $pending = [];
        foreach ($read->childList($group) as $r => $row) {
            if (!$read->is($row, NodeType::TableRow)) {
                continue;
            }
            $rowPath = $path . '/children/' . $r;
            $cells = self::row($read, $row, $rowPath, $pending, $unspelled);
            if ($cells !== null) {
                $rows[$rowPath] = $cells;
            }
        }
        // A row span that reaches past the last row of its group has no row for its marks.
        foreach ($pending as [$at, $left]) {
            if ($left > 0 && !in_array($at, $unspelled, true)) {
                $unspelled[] = $at;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $row
     * @param string $path
     * @param array<int, array{0: string, 1: int, 2: int}> $pending
     * @param array<string> $unspelled
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>|null The cells with the
     *   marks, or null where it needs none.
     */
    private static function row(NodeRead $read, Node|array $row, string $path, array &$pending, array &$unspelled): ?array
    {
        $out = [];
        $column = 0;
        $changed = false;
        $children = $read->childList($row);
        $cells = array_values($children);
        $keys = array_keys($children);
        foreach ($cells as $n => $cell) {
            $changed = self::takePending($read, $pending, $column, $out, $cell, $unspelled) || $changed;
            $at = $path . '/children/' . $keys[$n];
            $out[] = [$cell, $at];
            if ($read->span($cell) === 'rowspan' && isset($pending[$column])) {
                $pending[$column][1]--;
            }
            $colspan = $read->colspan($cell) ?? 1;
            $missing = self::addColumns($read, $cells, $n, $colspan, $at, $out);
            $changed = $changed || $missing > 0;
            $rowspan = $read->rowspan($cell) ?? 1;
            if ($rowspan > 1) {
                $pending[$column] = [$at, $rowspan - 1, $colspan];
            }
            $column += 1 + $missing;
        }
        $changed = self::takePending($read, $pending, $column, $out, null, $unspelled) || $changed;
        // A row span that no cell of this row reaches has no place in it.
        foreach ($pending as $start => $held) {
            if ($start >= $column && $held[1] > 0) {
                $pending[$start][1]--;
                if (!in_array($held[0], $unspelled, true)) {
                    $unspelled[] = $held[0];
                }
            }
        }

        return $changed ? $out : null;
    }

    /**
     * Adds the `<` marks of the cell `$cells[$n]` that the tree does not hold behind it. Returns how many it added.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $cells
     * @param int $n
     * @param int $colspan
     * @param string $at The path of the cell.
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}> $out
     *
     * @return int
     */
    private static function addColumns(NodeRead $read, array $cells, int $n, int $colspan, string $at, array &$out): int
    {
        if ($read->has($cells[$n], 'span')) {
            return 0;
        }
        $missing = $colspan - 1 - self::markedColumns($read, $cells, $n, $colspan);
        for ($k = 0; $k < $missing; $k++) {
            $out[] = [self::mark('colspan'), $at];
        }

        return $missing;
    }

    /**
     * How many of the `$colspan - 1` cells behind `$cells[$at]` are its marks.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $cells
     * @param int $at
     * @param int $colspan
     *
     * @return int
     */
    private static function markedColumns(NodeRead $read, array $cells, int $at, int $colspan): int
    {
        $held = 0;
        while ($held < $colspan - 1 && $read->span($cells[$at + 1 + $held] ?? null) === 'colspan') {
            $held++;
        }

        return $held;
    }

    /**
     * The marks of the row spans from above that hold the columns from `$column` on, before the cell `$next`.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, array{0: string, 1: int, 2: int}> $pending
     * @param int $column
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}> $out
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $next
     * @param array<string> $unspelled
     *
     * @return bool Whether a mark was added.
     */
    private static function takePending(
        NodeRead $read,
        array &$pending,
        int &$column,
        array &$out,
        Node|array|null $next,
        array &$unspelled,
    ): bool {
        $added = false;
        // A `^` the tree holds at the column is the mark of its row, so none is added.
        while (isset($pending[$column]) && $pending[$column][1] > 0 && $read->span($next) !== 'rowspan') {
            [$at, , $width] = $pending[$column];
            // A `^` below a cell of more than one column joins nothing, so that row span stays unspelled.
            if ($width === 1) {
                $out[] = [self::mark('rowspan'), $at];
                $added = true;
            } elseif (!in_array($at, $unspelled, true)) {
                $unspelled[] = $at;
            }
            $pending[$column][1]--;
            $column += $width;
        }

        return $added;
    }
}
