<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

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
        $above = [];
        $aboveSingle = [];
        foreach ($rows as $row) {
            $current = [];
            $single = [];
            $cover = [];
            $tall = [];
            $hasHeader = false;
            $hasOther = false;
            for ($column = 0, $width = count($row->cells); $column < $width; $column++) {
                $cell = $row->cells[$column];
                $left = $cover[$column - 1] ?? null;
                if ($cell->mark === '<' && $left !== null && !($tall[$left] ?? false)) {
                    $current[$column] = $current[$left];
                    $cover[$column] = $left;
                    $single[$column] = false;
                    $single[$left] = false;
                    $hasHeader = $hasHeader || $cell->header;

                    continue;
                }
                $aboveCell = $head > 0 && ($above[$column] ?? false) && ($aboveSingle[$column] ?? false);
                $validUp = $cell->mark === '^' && $aboveCell;
                $hasHeader = $hasHeader || $cell->header;
                $hasOther = $hasOther || !$validUp && !$cell->header;
                $current[$column] = $validUp ? $above[$column] : $cell->header;
                $cover[$column] = $column;
                $single[$column] = true;
                $tall[$column] = $validUp;
            }
            if (!$hasHeader || $hasOther) {
                break;
            }
            $head++;
            $above = $current;
            $aboveSingle = $single;
        }

        return $head;
    }

    private function prepareRow(TableItem $row, int $rowIndex): void
    {
        $current = [];
        $column = 0;
        foreach ($row->cells as $cell) {
            $cell->row = $rowIndex;
            $cell->col = $column;
            $cell->lines = $cell->ce > $cell->cs ? [$cell->cs, $cell->ce] : [];
            $current[$column] = $cell;
            if ($cell->mark === '') {
                $column++;

                continue;
            }
            $target = $this->target($cell, $rowIndex, $column, $current);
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
        $this->previous = $current;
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
        if ($row === 0 || $row === $this->headRows || $row === $this->footStart || isset($this->bodyStarts[$row])) {
            return null;
        }
        $target = $this->previous[$column] ?? null;

        return $target !== null && $target->colspan === 1 && $target->row + $target->rowspan === $row
            ? $target : null;
    }
}
