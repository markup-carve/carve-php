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
use MarkupCarve\Carve\Ast\TableGridRow;
use MarkupCarve\Carve\Node;

/**
 * The cell grid of a readonly table, which `TableGrid::expand()` places: the engine reads a shadow table of the groups,
 * rows and span fields only, so both trees share one placement.
 *
 * @internal
 */
final class TypedTableGrid
{
    /**
     * The readonly node of each shadow node, by object id; a grid entry holds the shadow nodes it is read with.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private array $typed = [];

    /**
     * Per row in order, its group and, per column, the cell that occupies the slot; a slot no cell reaches is null.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\TableGridRow>
     */
    public function expand(Table $table): array
    {
        $out = [];
        foreach (TableGrid::expand($this->shadow($table)) as $entry) {
            $row = $this->typed[spl_object_id($entry['row'])];
            assert($row instanceof TableRow);
            $cells = [];
            foreach ($entry['cells'] as $cell) {
                $typed = $cell === null ? null : $this->typed[spl_object_id($cell)];
                assert($typed === null || $typed instanceof TableCell);
                $cells[] = $typed;
            }
            $group = $this->typed[spl_object_id($entry['group'])];
            assert($group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot);
            $out[] = new TableGridRow($row, $group, $cells);
        }

        return $out;
    }

    /**
     * The columns and the spans of the cells, by object id, in a table whose marks do not spell every count.
     *
     * @return array{array<int, int>, array<int, array{0: int, 1: int}>} Per cell its column, and its rows and columns.
     */
    public function placed(Table $table): array
    {
        $grid = TableGrid::of($this->shadow($table));
        $grid->deriveSpans(true);
        $columns = [];
        $spans = [];
        foreach ($grid->rows as [$row]) {
            foreach ($row->children ?? [] as $cell) {
                if ($cell->kind === NodeType::TableCell) {
                    $id = spl_object_id($this->typed[spl_object_id($cell)]);
                    $columns[$id] = $grid->column[spl_object_id($cell)];
                    $spans[$id] = array_map(
                        static fn (string $field): int => TableGrid::written($cell, $field),
                        ['rowspan', 'colspan'],
                    );
                }
            }
        }

        return [$columns, $spans];
    }

    /**
     * The column that each cell starts in, by row and position: one cell object can stand in several places.
     *
     * @return list<list<int>>
     */
    public function cellColumns(Table $table): array
    {
        $grid = TableGrid::of($this->shadow($table));
        $rows = [];
        foreach ($grid->rows as [$row]) {
            $columns = [];
            foreach ($row->children ?? [] as $cell) {
                if ($cell->kind === NodeType::TableCell) {
                    $columns[] = $grid->column[spl_object_id($cell)];
                }
            }
            $rows[] = $columns;
        }

        return $rows;
    }

    private function shadow(Table $table): Node
    {
        $groups = [];
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            $rows = [];
            foreach ($group->children as $row) {
                if ($row instanceof TableRow) {
                    $rows[] = $this->remember(Node::of(NodeType::TableRow, array_map($this->cell(...), $row->children)), $row);
                }
            }
            $groups[] = $this->remember(Node::of($group->type(), $rows), $group);
        }

        return Node::of(NodeType::Table, $groups);
    }

    private function cell(AstNode $cell): Node
    {
        if (!$cell instanceof TableCell) {
            return $this->remember(Node::of($cell->type()), $cell);
        }
        $shadow = $this->remember(Node::of(NodeType::TableCell), $cell);
        $shadow->f = array_filter(
            ['colspan' => $cell->colspan, 'rowspan' => $cell->rowspan, 'span' => $cell->span?->value],
            static fn (int|string|null $value): bool => $value !== null,
        );

        return $shadow;
    }

    private function remember(Node $shadow, AstNode $typed): Node
    {
        $this->typed[spl_object_id($shadow)] = $typed;

        return $shadow;
    }
}
