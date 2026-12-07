<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Node;

/**
 * C2-A-173, C2-N-093: the snippet expansion rewrites the render's tree in place, but a finding points into the authored
 * tree. A node the expansion placed records the authored node a finding on it is located at, and a node placed in an
 * authored list records the use it replaced, so the walk counts one tree index per use.
 *
 * @internal
 */
final class Placement
{
    /**
     * Set on a document whose lists hold nodes placed in place of an authored use.
     *
     * @var string
     */
    public const PLACED = 'snippetsPlaced';

    /**
     * The authored node a finding on `$node` is located at: `$node` itself unless the expansion placed it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function standIn(Node $node): Node
    {
        return $node->standsFor ?? $node;
    }

    /**
     * Records that `$nodes` stand in the list of `$doc` in place of `$use`, or of the authored use `$use` itself replaced.
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param \MarkupCarve\Carve\Node $use
     *
     * @return void
     */
    public static function replace(Node $doc, array $nodes, Node $use): void
    {
        // A copied use outside an authored list replaces nothing the walk counts.
        $replaced = $use->replacesUse ?? ($use->standsFor === null ? $use : null);
        if ($replaced === null) {
            return;
        }
        $doc->layout[self::PLACED] = true;
        foreach ($nodes as $node) {
            $node->replacesUse = $replaced;
        }
    }
}
