<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use WeakMap;
use function count;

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
     * @var list<\MarkupCarve\Carve\Ast\Node> The claimed nodes in the order of their claims.
     */
    private array $order = [];

    /**
     * Each copy of a node: the claim view's, and the fallback's once lowering rebuilt it.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<\MarkupCarve\Carve\Ast\Node>>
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
        $this->order[] = $node;
    }

    public function count(): int
    {
        return count($this->order);
    }

    /**
     * Drops the claims after the first `$count`.
     */
    public function rewind(int $count): void
    {
        foreach (array_splice($this->order, $count) as $node) {
            unset($this->claims[$node]);
        }
    }

    /**
     * The claim of `$node` was refused after all.
     */
    public function kept(Node $node): void
    {
        unset($this->claims[$node]);
    }

    public function copied(Node $original, Node $copy): void
    {
        $this->copies[$original] ??= [];
        $this->copies[$original][] = $copy;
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
     * The node and every later stand-in of it, each after the one it stands in for.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function chain(Node $node): array
    {
        $chain = [$node];
        $seen = [spl_object_id($node) => true];
        for ($at = 0; isset($chain[$at]); $at++) {
            $current = $chain[$at];
            $next = $this->copies[$current] ?? [];
            if (isset($this->claims[$current])) {
                $next = [$this->claims[$current]];
            }
            foreach ($next as $standIn) {
                if (!isset($seen[spl_object_id($standIn)])) {
                    $seen[spl_object_id($standIn)] = true;
                    $chain[] = $standIn;
                }
            }
        }

        return $chain;
    }
}
