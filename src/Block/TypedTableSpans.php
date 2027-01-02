<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use function count;

/**
 * Resolves ordinary pipe-table span marks on open cell builders before readonly cells close.
 * Continuation fragments are handled separately from span coverage.
 *
 * @internal
 */
final class TypedTableSpans
{
    /**
     * @var array<int, \MarkupCarve\Carve\Block\TableCell>
     */
    private array $previous = [];

    private int $headRows = 0;

    private int $footStart = 0;

    /**
     * @var array<int, true>
     */
    private array $bodyStarts = [];

    /**
     * @param list<\MarkupCarve\Carve\Block\TableItem> $rows
     * @param int|null $declaredHead
     * @param int|null $declaredFoot
     * @param bool $emptyBodyPlan
     */
    public function configure(
        array $rows,
        ?int $declaredHead = null,
        ?int $declaredFoot = null,
        bool $emptyBodyPlan = false,
    ): void {
        $total = count($rows);
        $this->headRows = min($declaredHead ?? $this->countHeaderRows($rows), $total);
        if (
            $declaredHead === null && $declaredFoot !== null && $declaredFoot > 0 && $declaredFoot <= $total
            && $this->headRows > $total - $declaredFoot && $emptyBodyPlan
        ) {
            $this->headRows = $total - $declaredFoot;
        }
        $this->footStart = $declaredFoot === null || $declaredFoot <= 0
            ? $total : max($this->headRows, $total - $declaredFoot);
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TableItem> $rows
     * @param array<int, true> $bodyStarts
     */
    public function prepare(array $rows, array $bodyStarts = []): void
    {
        $this->bodyStarts = $bodyStarts;
        foreach ($rows as $rowIndex => $row) {
            $this->prepareRow($row, $rowIndex);
        }
    }

    public function headRows(): int
    {
        return $this->headRows;
    }

    public function footStart(): int
    {
        return $this->footStart;
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TableItem> $rows
     */
    private function countHeaderRows(array $rows): int
    {
        $head = 0;
        $above = new HeadRow();
        foreach ($rows as $row) {
            $columns = $row->cont === [] ? 0 : intdiv(max(array_map(count(...), $row->cont)), 2);
            $above = new HeadRow($row->cells, $head === 0 ? null : $above, $columns);
            if (!$above->isHead()) {
                break;
            }
            $head++;
        }

        return $head;
    }

    private function prepareRow(TableItem $row, int $rowIndex): void
    {
        $current = [];
        $column = 0;
        $wide = null;
        $wideEnd = 0;
        foreach ($row->cells as $cell) {
            $cell->row = $rowIndex;
            $cell->col = $column;
            $cell->lines = $cell->ce > $cell->cs ? [$cell->cs, $cell->ce] : [];
            $current[$column] = $cell;
            if ($cell->mark === '') {
                $column++;

                continue;
            }
            if ($wide !== null && $column < $wideEnd) {
                // C2-B-172: the run behind a `^` that extends a wider cell down covers columns that the cell has already.
                $cell->span = 'colspan';
                $current[$column] = $wide;
                $column++;

                continue;
            }
            $target = $this->target($cell, $rowIndex, $column, $current);
            if ($target === null && $cell->mark === '^') {
                $target = $wide = $this->wideTarget($row->cells, $rowIndex, $column);
                $wideEnd = $column + ($wide->colspan ?? 0);
            }
            if ($target === null) {
                $cell->mark = '';
                $column++;

                continue;
            }
            if ($cell->mark === '<') {
                $target->colspan++;
                $cell->span = 'colspan';
            } else {
                $target->rowspan++;
                $cell->span = 'rowspan';
            }
            $current[$column] = $target;
            $column++;
        }
        $this->joinContinuations($row, $current, $rowIndex);
        $this->previous = $current;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TableItem $row
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cover
     * @param int $rowIndex
     */
    private function joinContinuations(TableItem $row, array &$cover, int $rowIndex): void
    {
        $joins = [];
        $header = null;
        foreach ($row->cont as $line => $fragments) {
            $slots = $row->contSlots[$line] ?? [];
            for ($at = 0, $count = count($fragments); $at + 1 < $count; $at += 2) {
                $column = intdiv($at, 2);
                if (!isset($cover[$column])) {
                    $header ??= $this->continuationHeader($row->cells, $cover);
                    $cell = new TableCell($slots[$column] ?? $fragments[$at], -1);
                    $cell->row = $rowIndex;
                    $cell->col = $column;
                    $cell->header = $header;
                    $row->cells[$column] = $cell;
                    $cover[$column] = $cell;
                }
                if ($fragments[$at + 1] > $fragments[$at]) {
                    $cover[$column]->joined = true;
                    $joins[$column][] = [$cover[$column], $fragments[$at], $fragments[$at + 1], $line + 1];
                }
            }
        }
        ksort($joins);
        foreach ($joins as $column => $pieces) {
            foreach ($pieces as [$cell, $start, $end, $line]) {
                if ($cell->wrapAt === [] && $cell->lines !== []) {
                    $cell->wrapAt[] = [0, 0];
                }
                $cell->lines[] = $start;
                $cell->lines[] = $end;
                $cell->wrapAt[] = [$line, $rowIndex - $cell->row, $column - $cell->col];
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Block\TableCell> $cells
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cover
     */
    private function continuationHeader(array $cells, array $cover): bool
    {
        if ($cells === []) {
            return false;
        }
        foreach ($cells as $column => $cell) {
            if ($cell->mark === '^') {
                return false;
            }
            $visible = $cell->mark === '<' ? ($cover[$column] ?? $cell) : $cell;
            if (!$visible->header) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TableCell $cell
     * @param int $row
     * @param int $column
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $current
     */
    private function target(TableCell $cell, int $row, int $column, array $current): ?TableCell
    {
        if ($cell->mark === '<') {
            $target = $current[$column - 1] ?? null;

            return $target !== null && $target->rowspan === 1 && $target->col + $target->colspan === $column
                ? $target : null;
        }
        $target = $this->above($row, $column);

        return $target?->colspan === 1 ? $target : null;
    }

    /**
     * The cell of several columns that a `^` in its first column extends down, when the run of `<` cells behind the `^`
     * covers exactly its other columns (C2-B-172).
     *
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cells
     * @param int $row
     * @param int $column
     */
    private function wideTarget(array $cells, int $row, int $column): ?TableCell
    {
        $target = $this->above($row, $column);

        return $target !== null && $target->colspan > 1 && $target->col === $column
            && TableCell::runBehind($cells, $column) === $target->colspan - 1 ? $target : null;
    }

    /**
     * The cell of the same group that covers the column in the row above (C2-B-174).
     */
    private function above(int $row, int $column): ?TableCell
    {
        if ($row === 0 || $row === $this->headRows || $row === $this->footStart || isset($this->bodyStarts[$row])) {
            return null;
        }
        $target = $this->previous[$column] ?? null;

        return $target !== null && $target->row + $target->rowspan === $row ? $target : null;
    }
}
