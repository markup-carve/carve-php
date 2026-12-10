<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Block\TypedTableAlignment;

/**
 * The table alignment stage of a resolve for an export (C2-A-089): each column takes the alignment its head row marks,
 * as the engine derives it again for a tree with no parse.
 *
 * @internal
 */
final class TypedExportColumns
{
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
        $alignment = new TypedTableAlignment($table->children);
        $columns = [];
        $changed = false;
        foreach ($table->columns as $at => $column) {
            $resolved = $alignment->column($at, $column->align, $column->valign, $column->width);
            $same = $resolved->resolvedAlign === $column->resolvedAlign && $resolved->resolvedValign === $column->resolvedValign;
            $columns[] = $same
                ? $column
                : $column->withResolvedAlign($resolved->resolvedAlign)->withResolvedValign($resolved->resolvedValign);
            $changed = $changed || !$same;
        }

        return $changed ? $table->withColumns($columns) : $table;
    }
}
