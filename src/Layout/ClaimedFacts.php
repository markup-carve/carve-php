<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * Hands the facts of nodes without a position to their copies: a claim below a joined table row (C2-A-158) rebuilds
 * the row.
 *
 * @internal
 */
final readonly class ClaimedFacts
{
    public function __construct(private LayoutFacts $facts)
    {
    }

    public function carry(Document $parsed, Document $claimed): void
    {
        if (!$this->facts->hasUnplaced()) {
            return;
        }
        $before = $this->tables($parsed);
        foreach ($this->tables($claimed) as $range => $copies) {
            foreach ($copies as $copy) {
                $this->copy($before[$range][0] ?? $copy, $copy);
            }
        }
    }

    /**
     * @return array<string, non-empty-list<\MarkupCarve\Carve\Ast\Node\Table>> The tables of a tree by source range.
     */
    private function tables(Document $tree): array
    {
        $tables = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof Table && $node->pos !== null) {
                $tables[($node->pos->file ?? '') . ':' . $node->pos->startOffset . ':' . $node->pos->endOffset][] = $node;
            }
        }

        return $tables;
    }

    private function copy(Node $before, Node $after): void
    {
        if ($before === $after || $before::class !== $after::class) {
            return;
        }
        $this->facts->replaced($before, $after);
        $copies = $this->children($after);
        foreach ($this->children($before) as $index => $child) {
            if (isset($copies[$index])) {
                $this->copy($child, $copies[$index]);
            }
        }
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function children(Node $node): array
    {
        $children = $node->children ?? null;

        return is_array($children) ? array_filter($children, static fn (mixed $child): bool => $child instanceof Node) : [];
    }
}
