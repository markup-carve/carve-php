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
use function count;
use function is_int;

/**
 * Hands the facts of a joined table row, which has no position (C2-A-158), to the copy a claim made of it. A claim may
 * reorder rows and cells, so a copy is found by the nodes below it: by their positions, a joined text, which has none, by
 * itself, and a copy that holds neither by its text where no other joined node has the same.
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
        $copies = array_filter($this->unplaced($claimed), fn (Node $node): bool => !$this->facts->isUnplaced($node));
        if ($copies === []) {
            return;
        }
        $originals = array_filter($this->unplaced($parsed), $this->facts->isUnplaced(...));
        $marks = [];
        $walker = new NodeWalker($parsed);
        foreach ($originals as $original) {
            foreach ($this->marks($original, $walker) as $mark) {
                $marks[$mark] = $original;
            }
        }
        $lost = [];
        $walker = new NodeWalker($claimed);
        foreach ($copies as $copy) {
            $original = $this->marked($this->marks($copy, $walker), $marks);
            if ($original !== null) {
                $this->facts->replaced($original, $copy);
            } else {
                $lost[] = $copy;
            }
        }
        $texts = $lost === [] ? [] : $this->byText($originals);
        foreach ($this->byText($lost) as $text => $nodes) {
            // The children and the fallback of an extension may hold a copy each.
            if (count($texts[$text] ?? []) !== 1) {
                continue;
            }
            foreach ($nodes as $node) {
                $this->facts->replaced($texts[$text][0], $node);
            }
        }
    }

    /**
     * The original that holds the most of the marks of a copy, the first of equals.
     *
     * @param list<string> $marks
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $originals By mark.
     */
    private function marked(array $marks, array $originals): ?Node
    {
        $found = [];
        $counts = [];
        foreach ($marks as $mark) {
            $original = $originals[$mark] ?? null;
            if ($original !== null) {
                $id = spl_object_id($original);
                $found[$id] = $original;
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }
        $id = $counts === [] ? null : array_search(max($counts), $counts, true);

        return is_int($id) ? $found[$id] : null;
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function unplaced(Document $tree): array
    {
        // The children and the fallback of an extension may share their nodes.
        $nodes = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if (($node instanceof TableRow || $node instanceof TableCell || $node instanceof CellParagraph) && $node->pos === null) {
                $nodes[spl_object_id($node)] = $node;
            }
        }

        return $nodes;
    }

    /**
     * The kind of a node with the highest positions and the texts below it.
     *
     * @return list<string>
     */
    private function marks(Node $node, NodeWalker $walker): array
    {
        $kind = $node->type()->value;
        $marks = [];
        $pending = $walker->children($node);
        while ($pending !== []) {
            $inside = array_pop($pending);
            $pos = $inside->pos ?? null;
            if ($pos instanceof Position) {
                $marks[] = $kind . ':' . ($pos->file ?? '') . ':' . $pos->startOffset;
            } elseif ($inside instanceof Text) {
                $marks[] = $kind . '#' . spl_object_id($inside);
            } else {
                array_push($pending, ...$walker->children($inside));
            }
        }

        return array_reverse($marks);
    }

    /**
     * The nodes that hold text, by their kind and the texts below them.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<string, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private function byText(array $nodes): array
    {
        $byText = [];
        foreach ($nodes as $node) {
            $texts = [];
            foreach ((new NodeWalker($node))->walk() as $inside) {
                if ($inside instanceof Text) {
                    $texts[] = $inside->value;
                }
            }
            if ($texts !== []) {
                $byText[$node->type()->value . "\0" . implode("\0", $texts)][] = $node;
            }
        }

        return $byText;
    }
}
