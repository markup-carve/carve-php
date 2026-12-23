<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * Hands the facts of a joined table row, which has no position (C2-A-158), to the copy a claim made of it. A claim may
 * reorder rows, so a copy is found by the first node below it: by its position, or a joined text, which has none, by itself.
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
        $originals = [];
        foreach ($this->unplaced($parsed) as $node) {
            $key = $this->facts->isUnplaced($node) ? $this->key($node) : null;
            if ($key !== null) {
                $originals[$key] = $node;
            }
        }
        foreach ($this->unplaced($claimed) as $node) {
            $original = $this->facts->isUnplaced($node) ? null : $originals[$this->key($node) ?? ''] ?? null;
            if ($original !== null) {
                $this->facts->replaced($original, $node);
            }
        }
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function unplaced(Document $tree): array
    {
        $nodes = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if (($node instanceof TableRow || $node instanceof TableCell || $node instanceof CellParagraph) && $node->pos === null) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /**
     * The kind of a node with the first position or text below it, or null where there is neither.
     */
    private function key(Node $node): ?string
    {
        foreach ((new NodeWalker($node))->walk() as $inside) {
            $pos = $inside->pos ?? null;
            if ($pos instanceof Position) {
                return $node->type()->value . ':' . ($pos->file ?? '') . ':' . $pos->startOffset;
            }
            if ($inside instanceof Text) {
                return $node->type()->value . '#' . spl_object_id($inside);
            }
        }

        return null;
    }
}
