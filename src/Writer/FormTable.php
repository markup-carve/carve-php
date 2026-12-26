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
     * A table of the rows `$indexes` alone, in their order. Each row that marks a row span stands below a row of empty cells,
     * so the marks do not depend on the rows left out.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int> $indexes
     *
     * @return array{self, array<int, int|null>} The table and the index of each of its rows, null for an added one.
     */
    public function only(NodeRead $read, array $indexes): array
    {
        $wanted = array_flip($indexes);
        $at = 0;
        $groups = [];
        $rows = [];
        $places = [];
        foreach ($read->childList($this->table) as $group) {
            $kept = [];
            foreach ($read->childList($group) as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                if (isset($wanted[$at])) {
                    $alone = $this->rows[$at]->alone($read);
                    if ($alone->marksRowSpan()) {
                        $above = $alone->above();
                        $kept[] = $above->row;
                        $rows[] = $above;
                        $places[] = null;
                    }
                    $kept[] = $alone->row;
                    $rows[] = $alone;
                    $places[] = $at;
                }
                $at++;
            }
            if ($kept !== []) {
                $groups[] = $read->withChildren($group, $kept);
            }
        }

        return [new self(new Table($groups, $this->columns($rows)), $rows), $places];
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

        return new Table($groups, $this->columns($this->rows));
    }

    /**
     * The columns that `$rows` reach. No source holds a column behind them, so its loss would keep each escape from being
     * found.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\TableColumn>
     */
    private function columns(array $rows): array
    {
        $width = $rows === [] ? 0 : max(array_map(static fn (FormRow $row): int => count($row->cells), $rows));

        return array_slice($this->table->columns, 0, $width);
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
