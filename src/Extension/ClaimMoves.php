<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use WeakMap;

/**
 * Where the claim pass put the nodes of the parsed tree: each claimed node's extension node, and the copy a claim's
 * view holds of a node below it. The engine claims in place, so a parse finding names the node where it ended up.
 *
 * @internal
 */
final class ClaimMoves
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $claims;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $copies;

    /**
     * The tree the pass returned, before any later resolve rewrites it.
     */
    public ?Node $tree = null;

    public function __construct()
    {
        $this->claims = new WeakMap();
        $this->copies = new WeakMap();
    }

    public function claimed(Node $node, Node $extension): void
    {
        $this->claims[$node] = $extension;
    }

    public function copied(Node $original, Node $copy): void
    {
        $this->copies[$original] = $copy;
    }

    public function empty(): bool
    {
        return count($this->claims) === 0;
    }

    /**
     * The claimed nodes with their extension nodes.
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    public function claims(): WeakMap
    {
        return $this->claims;
    }

    /**
     * The node and each later stand-in of it, in the order the pass made them.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function chain(Node $node): array
    {
        $chain = [$node];
        $seen = [spl_object_id($node) => true];
        while (true) {
            $next = $this->claims[$node] ?? $this->copies[$node] ?? null;
            if ($next === null || isset($seen[spl_object_id($next)])) {
                return $chain;
            }
            $seen[spl_object_id($next)] = true;
            $chain[] = $node = $next;
        }
    }
}
