<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Node;

/**
 * C2-A-173, C2-N-093: the snippet expansion rewrites the render's tree in place, but a finding points into the authored
 * tree. Every node the expansion placed names the authored node a finding on it is located at (`STANDS_FOR`), and
 * a node placed in a list names the use it replaced, so a path walk gives one index per use and skips what was placed.
 *
 * @internal
 */
final class Placement
{
    /**
     * Layout key of a document the expansion placed nodes in.
     *
     * @var string
     */
    public const PLACED = 'snippetsPlaced';

    /**
     * Layout key of a node the expansion placed: the authored node a finding on it is located at.
     *
     * @var string
     */
    public const STANDS_FOR = 'snippetStandsFor';

    /**
     * Layout key of a node placed in a list: the use it stands in place of.
     *
     * @var string
     */
    public const REPLACES = 'snippetReplaces';

    /**
     * The authored node a finding on `$node` is located at: `$node` itself unless the expansion placed it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node
     */
    public function standIn(Node $node): Node
    {
        $authored = $node->layout[self::STANDS_FOR] ?? null;

        return $authored instanceof Node ? $authored : $node;
    }

    /**
     * Records that `$nodes` stand in their list of `$doc` in place of `$use`, or of the use `$use` itself replaced.
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param \MarkupCarve\Carve\Node $use
     *
     * @return void
     */
    public function replace(Node $doc, array $nodes, Node $use): void
    {
        $replaced = $use->layout[self::REPLACES] ?? $use;
        $doc->layout[self::PLACED] = true;
        foreach ($nodes as $node) {
            $node->layout[self::REPLACES] = $replaced;
        }
    }

    /**
     * Points the placement links of `$copy`, a node of a copied tree, at the copies of the nodes they name.
     *
     * @param \MarkupCarve\Carve\Node $copy
     * @param array<int, \MarkupCarve\Carve\Node> $copies The copy of each node, by the object id of the node.
     *
     * @return void
     */
    public function remap(Node $copy, array $copies): void
    {
        foreach ([self::STANDS_FOR, self::REPLACES] as $key) {
            $linked = $copy->layout[$key] ?? null;
            if ($linked instanceof Node && isset($copies[spl_object_id($linked)])) {
                $copy->layout[$key] = $copies[spl_object_id($linked)];
            }
        }
    }

    /**
     * Whether `$node` carries a placement link.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public function isLinked(Node $node): bool
    {
        return isset($node->layout[self::STANDS_FOR]) || isset($node->layout[self::REPLACES]);
    }
}
