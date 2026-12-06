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

    public function __construct(private int $headRows)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TableItem> $rows
     */
    public function prepare(array $rows): void
    {
        foreach ($rows as $rowIndex => $row) {
            $this->prepareRow($row, $rowIndex);
        }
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
        if ($row === 0 || $row === $this->headRows) {
            return null;
        }
        $target = $this->previous[$column] ?? null;

        return $target !== null && $target->colspan === 1 && $target->row + $target->rowspan === $row
            ? $target : null;
    }
}
