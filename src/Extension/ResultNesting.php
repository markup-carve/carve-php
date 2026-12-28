<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * How deep the nodes nest that a transform built. The walks over a tree recurse, so a deeper result ends in a stack error.
 *
 * @internal
 */
final readonly class ResultNesting
{
    /**
     * Far above the nesting a reader takes (C2-A-171), and below what the stack of a default PHP build holds.
     *
     * @var int
     */
    private const LIMIT = 8192;

    /**
     * The levels below `$result`, added to those of the claims around it, or null above the limit.
     *
     * @param \MarkupCarve\Carve\Ast\Node $result
     * @param \MarkupCarve\Carve\Extension\ClaimLink|null $chain
     * @param \MarkupCarve\Carve\Extension\GivenNodes $given Holds
     *   the nodes the transform was given, whose content the parse bounds.
     */
    public function of(Node $result, ?ClaimLink $chain, GivenNodes $given): ?int
    {
        $deepest = $chain === null ? 0 : $chain->nesting;
        $pending = [];
        // Most results hold given nodes only, so the first level is read without a walker.
        $first = $result instanceof BlockExtension || $result instanceof InlineExtension
            ? [$result->children, $result->fallback ?? [], ...array_values($result->slots->items ?? [])] : [[$result]];
        foreach ($first as $children) {
            foreach ($children as $child) {
                if ($child instanceof Node && !$given->holds($child)) {
                    $pending[] = [$child, $deepest + 1];
                }
            }
        }
        if ($pending === []) {
            return $deepest;
        }
        $walker = new NodeWalker($result);
        while ($pending !== []) {
            [$node, $depth] = array_pop($pending);
            if ($depth > self::LIMIT) {
                return null;
            }
            $deepest = max($deepest, $depth);
            foreach ($walker->children($node) as $child) {
                if (!$given->holds($child)) {
                    $pending[] = [$child, $depth + 1];
                }
            }
        }

        return $deepest;
    }
}
