<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Json\DecodedExpansions;
use WeakMap;

/**
 * The derived-text budget of a resolved tree (C2-H-201): abbreviation expansions past eight times `srcByteLength`, at
 * least `DecodedExpansions::MIN_BUDGET` bytes, are left off in document order, as the tree reads back from its JSON.
 *
 * @internal
 */
final class ExpansionBudget
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Abbreviation, true>
     */
    private WeakMap $dropped;

    public function __construct()
    {
        $this->dropped = new WeakMap();
    }

    public function apply(Document $doc): Document
    {
        $length = max(0, $doc->srcByteLength ?? 0);
        $remaining = max(DecodedExpansions::MIN_BUDGET, min($length, intdiv(PHP_INT_MAX, 8)) * 8);
        foreach ((new NodeWalker($doc))->filter(Abbreviation::class) as $node) {
            if (!$node instanceof Abbreviation || $node->expansion === null) {
                continue;
            }
            // The cost is the text the tree holds, where a NUL reads as U+FFFD.
            $cost = strlen(str_replace("\0", "\u{FFFD}", $node->expansion));
            if ($cost > $remaining) {
                $this->dropped[$node] = true;
            } else {
                $remaining -= $cost;
            }
        }

        return count($this->dropped) === 0 ? $doc : (new ChildListRewriter($this->withoutDropped(...)))->document($doc);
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
