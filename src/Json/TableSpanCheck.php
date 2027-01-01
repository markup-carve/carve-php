<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use stdClass;
use function count;
use function is_array;
use function is_string;

/**
 * The row spans of one table row group and the counts authored beside span marks (C2-A-093).
 *
 * @internal
 */
final class TableSpanCheck
{
    /**
     * @param \stdClass $group
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public function check(stdClass $group, string $path): void
    {
        $rows = [];
        foreach ($this->children($group) as $r => $row) {
            if ($row !== null && ($row->type ?? null) === 'table_row') {
                $rows[] = [$row, $r];
            }
        }
        foreach ($rows as $offset => [$row, $r]) {
            $cells = $this->children($row);
            foreach ($cells as $c => $cell) {
                if ($cell === null || isset($cell->span)) {
                    continue;
                }
                $cellPath = $path . '/children/' . $r . '/children/' . $c;
                if (($cell->rowspan ?? 1) > count($rows) - $offset) {
                    throw new CarveTreeError($cellPath, TreeErrorReason::ReaderCheck, 'table-rowspan-group');
                }
                $run = $this->markRun($cells, $c);
                $this->spanCounts($cell, $cellPath, $run, $this->marksBelow($rows, $offset, $c, $run));
            }
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function spanCounts(stdClass $cell, string $path, int $columns, int $rows): void
    {
        if ($columns > 0 && isset($cell->colspan) && $cell->colspan !== $columns + 1) {
            throw new CarveTreeError($path . '/colspan', TreeErrorReason::ReaderCheck, 'a count contradicts its authored span mark');
        }
        if ($rows > 0 && isset($cell->rowspan) && $cell->rowspan !== $rows + 1) {
            throw new CarveTreeError($path . '/rowspan', TreeErrorReason::ReaderCheck, 'a count contradicts its authored span mark');
        }
    }

    /**
     * @param array<int, \stdClass|null> $cells
     * @param int $at
     */
    private function markRun(array $cells, int $at): int
    {
        $count = 0;
        $total = count($cells);
        for ($next = $at + 1; $next < $total && $this->spanOf($cells[$next]) === 'colspan'; $next++) {
            $count++;
        }

        return $count;
    }

    /**
     * The children of a node by index, a child that is no object as null; a node without a children array has none.
     *
     * @return array<int, \stdClass|null>
     */
    private function children(stdClass $node): array
    {
        $children = $node->children ?? null;
        if (!is_array($children)) {
            return [];
        }
        $out = [];
        foreach ($children as $child) {
            $out[] = $child instanceof stdClass ? $child : (is_array($child) && !array_is_list($child) ? (object)$child : null);
        }

        return $out;
    }

    private function spanOf(?stdClass $cell): ?string
    {
        return $cell !== null && is_string($cell->span ?? null) ? $cell->span : null;
    }

    /**
     * The rows below with a mark that counts. Below a cell of several columns it has the same run of marks behind it.
     *
     * @param array<int, array{0: \stdClass, 1: int}> $rows
     * @param int $offset
     * @param int $at
     * @param int $run
     */
    private function marksBelow(array $rows, int $offset, int $at, int $run): int
    {
        $count = 0;
        $total = count($rows);
        for ($next = $offset + 1; $next < $total; $next++) {
            $cells = $this->children($rows[$next][0]);
            if ($this->spanOf($cells[$at] ?? null) !== 'rowspan' || ($run > 0 && $this->markRun($cells, $at) !== $run)) {
                break;
            }
            $count++;
        }

        return $count;
    }
}
