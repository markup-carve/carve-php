<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\Kinds;
use function floor;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function max;
use function min;

/**
 * C2-A-093: which span counts of a table with marks its marks spell; the other counts are imported.
 *
 * @internal
 */
final class SpelledCounts
{
    /**
     * The spelled counts by group, row and cell. A count of 1 needs no mark, so it is one of them.
     *
     * @param array<int, array<int, array<int, array{string|null, int|null, int|null}>>> $groups Per cell `span`, `colspan`, `rowspan`.
     *
     * @return array<int, array<int, array<int, array<string, true>>>>
     */
    public function of(array $groups): array
    {
        $joined = $this->allBesideMarks($groups) ? null : $this->joined($groups);
        $out = [];
        foreach ($groups as $g => $rows) {
            foreach ($rows as $r => $cells) {
                foreach ($cells as $c => [, $colspan, $rowspan]) {
                    if ($colspan !== null && ($colspan === 1 || $joined === null || isset($joined[$g][$r][$c]['colspan']))) {
                        $out[$g][$r][$c]['colspan'] = true;
                    }
                    if ($rowspan !== null && ($rowspan === 1 || $joined === null || isset($joined[$g][$r][$c]['rowspan']))) {
                        $out[$g][$r][$c]['rowspan'] = true;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * C2-A-162: the table without the counts its marks spell.
     */
    public function without(Table $table): Table
    {
        if (!$this->marked($table)) {
            return $table;
        }
        $groups = [];
        foreach ($table->children as $g => $group) {
            foreach ($this->rowsOf($group) as $r => $row) {
                $groups[$g][$r] = [];
                foreach ($row->children as $c => $cell) {
                    if ($cell instanceof TableCell) {
                        $groups[$g][$r][$c] = [$cell->span?->value, $cell->colspan, $cell->rowspan];
                    }
                }
            }
        }
        $spelled = $this->of($groups);
        $children = $table->children;
        foreach ($spelled as $g => $rows) {
            $group = $children[$g];
            if ($group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot) {
                $children[$g] = $group->withChildren($this->bareRows($group->children, $rows));
            }
        }

        return $table->withChildren($children);
    }

    /**
     * `without()` of a table as decoded JSON.
     *
     * @param array<mixed> $table
     *
     * @return array<mixed>
     */
    public function withoutInJson(array $table): array
    {
        if (!$this->hasMarksInJson($table)) {
            return $table;
        }
        $groups = [];
        foreach ($this->listOf($table) as $g => $group) {
            foreach ($this->listOf($group) as $r => $row) {
                if (!is_array($row) || Kinds::name($row) !== 'table_row') {
                    continue;
                }
                $groups[$g][$r] = [];
                foreach ($this->listOf($row) as $c => $cell) {
                    if (is_array($cell) && Kinds::name($cell) === 'table_cell') {
                        $span = $cell['span'] ?? null;
                        $colspan = $cell['colspan'] ?? null;
                        $rowspan = $cell['rowspan'] ?? null;
                        $groups[$g][$r][$c] = [
                            is_string($span) ? $span : null,
                            is_int($colspan) || is_float($colspan) ? $this->whole($colspan) : null,
                            is_int($rowspan) || is_float($rowspan) ? $this->whole($rowspan) : null,
                        ];
                    }
                }
            }
        }

        return $this->withoutFields($table, $this->of($groups));
    }

    /**
     * JSON may write a whole number as `2.0`. The cap keeps the cast exact.
     */
    private function whole(float|int $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return floor($value) === $value ? (int)max(0, min($value, TableGrid::UNBOUNDED)) : null;
    }

    /**
     * C2-A-093: a cell of the rows of the table carries a span mark.
     *
     * @param array<mixed> $table
     */
    public function hasMarksInJson(array $table): bool
    {
        foreach ($this->listOf($table) as $group) {
            foreach ($this->listOf($group) as $row) {
                foreach ($this->listOf($row) as $cell) {
                    if (is_array($cell) && Kinds::name($cell) === 'table_cell' && isset($cell['span'])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The node without the marked fields of the nodes below it.
     *
     * @param array<mixed> $node
     * @param array<mixed> $fields By child index at each level, then the fields to drop.
     *
     * @return array<mixed>
     */
    private function withoutFields(array $node, array $fields): array
    {
        if (is_string(array_key_first($fields))) {
            return array_diff_key($node, $fields);
        }
        $children = $this->listOf($node);
        foreach ($fields as $at => $below) {
            $child = $children[$at] ?? null;
            if (is_array($child) && is_array($below)) {
                $children[$at] = $this->withoutFields($child, $below);
            }
        }
        $node['children'] = $children;

        return $node;
    }

    /**
     * @return list<mixed>
     */
    private function listOf(mixed $node): array
    {
        return is_array($node) && is_array($node['children'] ?? null) ? array_values($node['children']) : [];
    }

    private function marked(Table $table): bool
    {
        foreach ($table->children as $group) {
            foreach ($this->rowsOf($group) as $row) {
                foreach ($row->children as $cell) {
                    if ($cell instanceof TableCell && $cell->span !== null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\Node\TableRow>
     */
    private function rowsOf(AstNode $group): array
    {
        return $group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot
            ? array_filter($group->children, static fn (AstNode $row): bool => $row instanceof TableRow)
            : [];
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param array<int, T> $rows
     * @param array<int, array<int, array<string, true>>> $spelled
     *
     * @return array<int, T|\MarkupCarve\Carve\Ast\Node\TableRow>
     */
    private function bareRows(array $rows, array $spelled): array
    {
        foreach ($spelled as $r => $cells) {
            $row = $rows[$r];
            if (!$row instanceof TableRow) {
                continue;
            }
            $children = $row->children;
            foreach ($cells as $c => $fields) {
                $cell = $children[$c];
                if ($cell instanceof TableCell) {
                    $cell = isset($fields['colspan']) ? $cell->withColspan(null) : $cell;
                    $children[$c] = isset($fields['rowspan']) ? $cell->withRowspan(null) : $cell;
                }
            }
            $rows[$r] = $row->withChildren($children);
        }

        return $rows;
    }

    /**
     * Whether each count has its mark directly behind or below the cell. Then the table has no imported count, so every
     * cell holds one column and no grid is needed.
     *
     * @param array<int, array<int, array<int, array{string|null, int|null, int|null}>>> $groups
     */
    private function allBesideMarks(array $groups): bool
    {
        foreach ($groups as $rows) {
            $rows = array_map(array_values(...), array_values($rows));
            foreach ($rows as $r => $cells) {
                foreach ($cells as $c => [$span, $colspan, $rowspan]) {
                    if (!$this->spans($colspan) && !$this->spans($rowspan)) {
                        continue;
                    }
                    // The grid tells whether a mark joins a cell, which makes its own counts mean nothing.
                    if ($span !== null) {
                        return false;
                    }
                    $run = $this->runBehind($cells, $c);
                    if (
                        ($this->spans($colspan) && $run === 0)
                        // C2-B-172: a `^` below a cell of several columns joins it with the same run behind it only.
                        || ($this->spans($rowspan) && (($rows[$r + 1][$c][0] ?? null) !== 'rowspan'
                            || ($run > 0 && $this->runBehind($rows[$r + 1], $c) !== $run)))
                    ) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * The number of `<` cells directly behind a cell.
     *
     * @param list<array{string|null, int|null, int|null}> $cells
     * @param int $c
     */
    private function runBehind(array $cells, int $c): int
    {
        $run = 0;
        while (($cells[$c + 1 + $run][0] ?? null) === 'colspan') {
            $run++;
        }

        return $run;
    }

    private function spans(?int $count): bool
    {
        return $count !== null && $count > 1;
    }

    /**
     * @param array<int, array<int, array<int, array{string|null, int|null, int|null}>>> $groups
     *
     * @return array<int, array<int, array<int, array<string, true>>>> The axes in which a mark joins each cell.
     */
    private function joined(array $groups): array
    {
        $table = [];
        $ids = [];
        foreach ($groups as $g => $rows) {
            $group = [];
            foreach ($rows as $r => $cells) {
                $row = [];
                foreach ($cells as $c => [$span, $colspan, $rowspan]) {
                    $cell = Node::of(NodeType::TableCell);
                    $cell->f = array_filter(
                        ['span' => $span, 'colspan' => $colspan, 'rowspan' => $rowspan],
                        static fn (int|string|null $value): bool => $value !== null,
                    );
                    $row[] = $cell;
                    $ids[$g][$r][$c] = spl_object_id($cell);
                }
                $group[] = Node::of(NodeType::TableRow, $row);
            }
            $table[] = Node::of(NodeType::TableBody, $group);
        }
        $shadow = Node::of(NodeType::Table, $table);
        $joins = TableGrid::of($shadow)->deriveSpans(true);

        $out = [];
        foreach ($ids as $g => $rows) {
            foreach ($rows as $r => $cells) {
                foreach ($cells as $c => $id) {
                    $out[$g][$r][$c] = $joins[$id] ?? [];
                }
            }
        }

        return $out;
    }
}
