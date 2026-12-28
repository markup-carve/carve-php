<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Resolve\TableGrid;

/**
 * C2-B-172: the tables of a tree with the span counts that their marks give, as a parse derives them. Where spans overlap,
 * a supplied count has no mark, and a write of the table with that count would add marks at each pass.
 *
 * @internal
 */
final readonly class DerivedCounts
{
    public function __construct(private NodeRead $read)
    {
    }

    public function in(Document $tree): Document
    {
        return (new ChildListRewriter($this->tables(...)))->document($tree);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function tables(array $nodes): array
    {
        return array_map(fn (Node $node): Node => $node instanceof Table ? $this->derived($node) : $node, $nodes);
    }

    private function derived(Table $table): Node
    {
        $marks = $this->withCells($table, static fn (TableCell $cell): TableCell => $cell->withColspan(null)->withRowspan(null));
        $decoded = TreeDecoder::fromArray(['type' => NodeType::Table] + (new ReadonlyInput())->subtree($marks));
        if ($decoded === null) {
            return $table;
        }
        $grid = TableGrid::of($decoded);
        $grid->deriveSpans();
        $cells = [];
        foreach ($grid->rows as [$row]) {
            array_push($cells, ...array_values($row->children ?? []));
        }
        $at = 0;

        return $this->withCells($marks, static function (TableCell $cell) use ($cells, &$at): TableCell {
            $fields = $cells[$at++]->f ?? [];
            [$colspan, $rowspan] = [$fields['colspan'] ?? null, $fields['rowspan'] ?? null];

            return $cell->withColspan(is_int($colspan) ? $colspan : null)->withRowspan(is_int($rowspan) ? $rowspan : null);
        });
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\TableCell): \MarkupCarve\Carve\Ast\Node\TableCell $edit
     */
    private function withCells(Node $node, Closure $edit): Node
    {
        $children = [];
        foreach ($this->read->childList($node) as $child) {
            $children[] = match (true) {
                $child instanceof TableCell => $edit($child),
                $this->read->childList($child) !== [] => $this->withCells($child, $edit),
                default => $child,
            };
        }

        return $this->read->withChildren($node, $children);
    }
}
