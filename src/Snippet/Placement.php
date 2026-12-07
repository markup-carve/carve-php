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
     * @var string
     */
    private const STAND_IN = 'snippetStandIn';

    /**
     * @var string
     */
    private const REPLACES = 'snippetReplaces';

    /**
     * Records that `$node`, placed by the expansion, stands for the authored node `$authored`.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Node $authored
     *
     * @return void
     */
    public static function standFor(Node $node, Node $authored): void
    {
        $node->layout[self::STAND_IN] = $authored;
    }

    /**
     * The authored node a finding on `$node` is located at: `$node` itself unless the expansion placed it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function standIn(Node $node): Node
    {
        $authored = $node->layout[self::STAND_IN] ?? null;

        return $authored instanceof Node ? $authored : $node;
    }

    /**
     * Records that `$nodes` stand in the list in place of `$use`, or of the authored use `$use` itself replaced.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param \MarkupCarve\Carve\Node $use
     *
     * @return void
     */
    public static function replace(array $nodes, Node $use): void
    {
        // A copied use outside an authored list replaces nothing the walk counts.
        $replaced = self::replaced($use) ?? (isset($use->layout[self::STAND_IN]) ? null : $use);
        if ($replaced === null) {
            return;
        }
        foreach ($nodes as $node) {
            $node->layout[self::REPLACES] = $replaced;
        }
    }

    /**
     * The authored use `$node` stands in place of in its list, or null for an authored node.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    public static function replaced(Node $node): ?Node
    {
        $use = $node->layout[self::REPLACES] ?? null;

        return $use instanceof Node ? $use : null;
    }
}
