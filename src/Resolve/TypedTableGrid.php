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
