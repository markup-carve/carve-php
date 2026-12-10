<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\TableAlign;
use MarkupCarve\Carve\Ast\Enum\TableVerticalAlign;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Resolve\TypedTableGrid;
use WeakMap;

/**
 * The table alignment stage of a resolve for an export (C2-A-089, Resolver::table()): each column takes the mark of the
 * head cell that starts at it in the grid, else its own alignment, as the engine derives them again for a tree with no
 * parse.
 *
 * @internal
 */
final class TypedExportColumns
{
    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Enum\TableAlign>
     */
    private array $align = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Enum\TableVerticalAlign>
     */
    private array $valign = [];

    public function of(Document $doc): Document
    {
        return (new ChildListRewriter($this->tables(...)))->document($doc);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function tables(array $items, ChildSlot $slot): array
    {
        return array_map(fn (Node $node): Node => $node instanceof Table ? $this->table($node) : $node, $items);
    }

    private function table(Table $table): Table
    {
        $this->headMarks($table);
        $columns = [];
        $changed = false;
        foreach ($table->columns as $at => $column) {
            $resolved = $this->resolved($column, $this->align[$at] ?? null, $this->valign[$at] ?? null);
            $changed = $changed || $resolved !== $column;
            $columns[] = $resolved;
        }

        return $changed ? $table->withColumns($columns) : $table;
    }

    /**
     * Resolver::headMarks(): the alignment of each head cell that is no span mark, at the grid column it starts in.
     */
    private function headMarks(Table $table): void
    {
        $this->align = [];
        $this->valign = [];
        $seen = new WeakMap();
        foreach ((new TypedTableGrid())->expand($table) as $row) {
            if (!$row->group instanceof TableHead) {
                continue;
            }
            foreach ($row->cells as $column => $cell) {
                if ($cell === null || isset($seen[$cell]) || $cell->span !== null) {
                    continue;
                }
                $seen[$cell] = true;
                if ($cell->align !== null) {
                    $this->align[$column] = $cell->align;
                }
                if ($cell->valign !== null) {
                    $this->valign[$column] = $cell->valign;
                }
            }
        }
    }

    private function resolved(TableColumn $column, ?TableAlign $mark, ?TableVerticalAlign $verticalMark): TableColumn
    {
        $align = $mark ?? $column->align;
        $valign = $verticalMark ?? $column->valign;
        if ($align === $column->resolvedAlign && $valign === $column->resolvedValign) {
            return $column;
        }

        return $column->withResolvedAlign($align)->withResolvedValign($valign);
    }
}
