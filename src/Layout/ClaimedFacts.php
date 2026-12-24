<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\InlineContent;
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
        $before = $this->unplaced($parsed);
        $after = $this->unplaced($claimed);
        $copies = array_diff_key($after, $before);
        if ($copies === []) {
            return;
        }
        $originals = array_filter($before, $this->facts->isUnplaced(...));
        $marks = [];
        $walker = new NodeWalker($parsed);
        foreach ($originals as $original) {
            foreach ($this->marks($original, $walker) as $votes) {
                $marks += array_fill_keys($votes, $original);
            }
        }
        $lost = [];
        $walker = new NodeWalker($claimed);
        foreach ($copies as $copy) {
            $votes = [];
            foreach ($this->marks($copy, $walker) as $part) {
                $votes[] = $this->most(array_map(static fn (string $mark): ?Node => $marks[$mark] ?? null, $part));
            }
            $original = $this->most($votes);
            if ($original !== null) {
                $this->hand($original, $copy);
            } else {
                $lost[] = $copy;
            }
        }
        // The row of a CSV table has no position and no facts. One the claim left alone is no original of a copy.
        $texts = $lost === [] ? [] : $this->byText($originals + array_diff_key($before, $after));
        foreach ($this->byText($lost) as $text => $nodes) {
            // The children and the fallback of an extension may hold a copy each.
            if (count($texts[$text] ?? []) !== 1) {
                continue;
            }
            foreach ($nodes as $node) {
                $this->hand($texts[$text][0], $node);
            }
        }
    }

    /**
     * A wrap names a child of its paragraph, so it stays where the copy has that child in the same place.
     */
    private function hand(Node $original, Node $copy): void
    {
        $this->facts->replaced($original, $copy);
        if ($original instanceof CellParagraph && $copy instanceof CellParagraph) {
            $kept = [];
            foreach ($copy->children as $at => $child) {
                $kept[$at] = $this->same($original->children[$at] ?? null, $child);
            }
            $this->facts->keepWraps($copy, array_filter($kept));
        }
    }

    private function same(?InlineContent $original, InlineContent $copy): bool
    {
        if ($original === $copy || $original === null) {
            return $original !== null;
        }
        if ($original instanceof Text && $copy instanceof Text) {
            return $original->value === $copy->value;
        }
        $from = $original->pos ?? null;
        $to = $copy->pos ?? null;

        return $from instanceof Position && $to instanceof Position
            && $from->startOffset === $to->startOffset && $from->file === $to->file;
    }

    /**
     * The node most of the votes are for, the first of equals.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node|null> $votes
     */
    private function most(array $votes): ?Node
    {
        $found = [];
        $counts = [];
        foreach (array_filter($votes) as $node) {
            $id = spl_object_id($node);
            $found[$id] = $node;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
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
     * The kind of a node with the highest positions and the texts below it, by the cell of a row or the inline of a cell.
     *
     * @return list<list<string>>
     */
    private function marks(Node $node, NodeWalker $walker): array
    {
        $kind = $node->type()->value;
        $marks = [];
        $parts = $walker->children($node instanceof TableCell ? $node->children[0] ?? $node : $node);
        foreach ($parts as $part) {
            $found = [];
            $pending = [$part];
            while ($pending !== []) {
                $inside = array_pop($pending);
                $pos = $inside->pos ?? null;
                if ($pos instanceof Position) {
                    $found[] = $kind . ':' . ($pos->file ?? '') . ':' . $pos->startOffset;
                } elseif ($inside instanceof Text) {
                    $found[] = $kind . '#' . spl_object_id($inside);
                } else {
                    array_push($pending, ...$walker->children($inside));
                }
            }
            $marks[] = $found;
        }

        return $marks;
    }

    /**
     * The nodes that hold text, by their kind and the texts below them. The cells of a row count in any order.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<string, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private function byText(array $nodes): array
    {
        $byText = [];
        foreach ($nodes as $node) {
            $parts = array_map($this->text(...), $node instanceof TableRow ? $node->children : [$node]);
            if (implode('', $parts) !== '') {
                sort($parts, SORT_STRING);
                $byText[$node->type()->value . "\0" . implode("\1", $parts)][] = $node;
            }
        }

        return $byText;
    }

    private function text(Node $node): string
    {
        $text = '';
        foreach ((new NodeWalker($node))->walk() as $inside) {
            if ($inside instanceof Text) {
                $text .= $inside->value . "\0";
            }
        }

        return $text;
    }
}
