<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * The rows of a table with their cells in `CellForms`.
 *
 * @internal
 */
final readonly class FormTable
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     */
    public function __construct(public Table $table, public array $rows)
    {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     */
    public function withRows(array $rows): self
    {
        return new self($this->table, array_replace($this->rows, $rows));
    }

    /**
     * The table, read from a source, without the marks of its spans in the rows where `$tree` leaves these out.
     */
    public function like(self $tree, NodeRead $read): self
    {
        $rows = $this->rows;
        foreach ($rows as $at => $row) {
            $rows[$at] = $row->withoutMarks($read, count(($tree->rows[$at] ?? $row)->cells));
        }

        return new self($this->table, $rows);
    }

    /**
     * The rows that a span starts in or reaches into, by index.
     *
     * @return array<int, true>
     */
    public function spanned(NodeRead $read): array
    {
        $spanned = [];
        $end = 0;
        foreach ($this->rows as $at => $row) {
            if ($at < $end || $row->hasSpan($read)) {
                $spanned[$at] = true;
            }
            $end = max($end, $at + $row->height($read));
        }

        return $spanned;
    }

    /**
     * A table of the rows `$indexes` alone, in their order.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int> $indexes
     */
    public function only(NodeRead $read, array $indexes): self
    {
        $wanted = array_flip($indexes);
        $at = 0;
        $groups = [];
        $rows = [];
        foreach ($read->childList($this->table) as $group) {
            $kept = [];
            foreach ($read->childList($group) as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                if (isset($wanted[$at])) {
                    $kept[] = $row;
                    $rows[] = $this->rows[$at];
                }
                $at++;
            }
            if ($kept !== []) {
                $groups[] = $read->withChildren($group, $kept);
            }
        }

        return new self(new Table($groups, $this->table->columns), $rows);
    }

    /**
     * The table without its caption, attributes and comments, which its rows do not need.
     */
    public function node(NodeRead $read, CellPrints $prints): Table
    {
        $at = 0;
        $groups = [];
        foreach ($read->childList($this->table) as $group) {
            $rows = [];
            foreach ($read->childList($group) as $row) {
                if ($row instanceof TableRow) {
                    $rows[] = $this->rows[$at++]->node($read, $prints);
                }
            }
            if ($rows !== []) {
                $groups[] = $read->withChildren($group, $rows);
            }
        }

        return new Table($groups, $this->table->columns);
    }

    /**
     * The indexes of the rows that differ from those of `$other`; every row where the counts differ.
     *
     * @return array<int>
     */
    public function differing(self $other, CellPrints $prints): array
    {
        if (count($this->rows) !== count($other->rows)) {
            return array_keys($this->rows);
        }
        $differing = [];
        foreach ($this->rows as $at => $row) {
            if (!$row->equals($other->rows[$at], $prints)) {
                $differing[] = $at;
            }
        }

        return $differing;
    }
}
