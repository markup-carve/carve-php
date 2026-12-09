<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use Generator;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Json\DecodedExpansions;
use WeakMap;

/**
 * The derived-text budget of a resolved tree (C2-H-201): abbreviation expansions past eight times `srcByteLength`, at
 * least `DecodedExpansions::MIN_BUDGET` bytes, are left off in the order `DecodedExpansions` spends the budget (a
 * node, its title, its children, then its other slots), as the tree reads back from its JSON.
 *
 * @internal
 */
final class ExpansionBudget
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Abbreviation, true>
     */
    private WeakMap $dropped;

    private NodeWalker $walker;

    public function __construct()
    {
        $this->dropped = new WeakMap();
    }

    public function apply(Document $doc): Document
    {
        $this->walker = new NodeWalker($doc);
        $length = max(0, $doc->srcByteLength ?? 0);
        $remaining = max(DecodedExpansions::MIN_BUDGET, min($length, intdiv(PHP_INT_MAX, 8)) * 8);
        $total = 0;
        foreach ($this->walker->filter(Abbreviation::class) as $node) {
            $total += $node instanceof Abbreviation ? $this->cost($node) : 0;
        }
        if ($total <= $remaining) {
            return $doc;
        }
        foreach ($this->inDecoderOrder($doc) as $node) {
            if (!$node instanceof Abbreviation || $node->expansion === null) {
                continue;
            }
            $cost = $this->cost($node);
            if ($cost > $remaining) {
                $this->dropped[$node] = true;
            } else {
                $remaining -= $cost;
            }
        }

        return count($this->dropped) === 0 ? $doc : (new ChildListRewriter($this->withoutDropped(...)))->document($doc);
    }

    /**
     * The text the tree holds, where a NUL reads as U+FFFD.
     */
    private function cost(Abbreviation $node): int
    {
        return $node->expansion === null ? 0 : strlen(str_replace("\0", "\u{FFFD}", $node->expansion));
    }

    /**
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function inDecoderOrder(Node $node): Generator
    {
        yield $node;

        $first = [];
        foreach (['title', 'children'] as $slot) {
            $items = property_exists($node, $slot) ? $node->{$slot} : null;
            foreach (is_array($items) ? $items : [] as $item) {
                if ($item instanceof Node) {
                    $first[spl_object_id($item)] = true;

                    yield from $this->inDecoderOrder($item);
                }
            }
        }
        foreach ($this->walker->children($node) as $child) {
            if (!isset($first[spl_object_id($child)])) {
                yield from $this->inDecoderOrder($child);
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function withoutDropped(array $nodes): array
    {
        return array_map(
            fn (Node $node): Node => $node instanceof Abbreviation && isset($this->dropped[$node]) ? $node->withExpansion(null) : $node,
            $nodes,
        );
    }
}
