<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use WeakMap;

/**
 * The nodes a render view writes in place of nodes of the tree it is read from (C2-T-054), so the view shares every
 * node it does not change with the tree.
 *
 * @internal
 */
final class TypedViewOverlay
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private WeakMap $replacements;

    public function __construct()
    {
        $this->replacements = new WeakMap();
    }

    /**
     * Writes `$nodes` where `$node` stands in its list.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function replace(Node $node, array $nodes): void
    {
        $this->replacements[$node] = $nodes;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>|null The nodes written in place of `$node`, or null for `$node` itself.
     */
    public function replacementsOf(Node $node): ?array
    {
        return $this->replacements[$node] ?? null;
    }

    public function isEmpty(): bool
    {
        return count($this->replacements) === 0;
    }
}
