<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Extension\ClaimMoves;
use WeakMap;

/**
 * The paths of parse findings once the claim pass ran (C2-X-005). A claim replaces its node in place, so a path
 * outside every claimed node stays. The engine builds a claimed node's content anew, so a finding below it has no
 * node, except `duplicate-id`, which it finds after the claims in the view resolution visits (C2-X-032): the slots of
 * an extension with a renderer, the fallback of one without.
 *
 * @internal
 */
final class ClaimedPaths
{
    /**
     * The paths of the claimed nodes in the tree before the claims, outermost first.
     *
     * @var list<string>
     */
    private array $claimed = [];

    /**
     * The extension nodes whose slots resolution visits.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    private ?WeakMap $slotViews = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root The tree before the claims.
     * @param \MarkupCarve\Carve\Extension\ClaimMoves $moves
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $paths The finding targets' paths in that tree.
     * @param array<string, mixed> $rendered The extensions with a renderer, by name and version (`Options::$rendered`).
     */
    public function __construct(private Node $root, private ClaimMoves $moves, private WeakMap $paths, private array $rendered)
    {
        $nodes = [];
        foreach ($moves->claims() as $node => $extension) {
            $nodes[] = $node;
        }
        foreach ((new TypedNodePaths())->collect($root, $nodes) as $path) {
            $this->claimed[] = $path;
        }
        usort($this->claimed, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
    }

    public function of(Node $target, DiagnosticCode $code): ?string
    {
        $path = $this->paths[$target] ?? (new TypedNodePaths())->collect($this->root, [$target])[$target] ?? null;
        if ($path === null) {
            return null;
        }
        $this->paths[$target] = $path;
        $tree = $this->moves->tree;
        foreach ($this->claimed as $at) {
            if ($path === $at) {
                // The engine finds duplicate ids after the claims, on the extension node that took the id; any other
                // finding names the node the claim replaced.
                return $code === DiagnosticCode::DuplicateId ? $path : null;
            }
            if (!str_starts_with($path, $at . '/')) {
                continue;
            }
            if ($code !== DiagnosticCode::DuplicateId || $tree === null) {
                // The engine builds the claimed node's content anew, so its other findings below it have no node.
                return null;
            }

            return $this->last($tree, $this->moves->chain($target), $at);
        }

        return $path;
    }

    /**
     * Whether resolution visits a node of the tree before the claims, in its place after them.
     */
    public function visible(Node $target): bool
    {
        return $this->of($target, DiagnosticCode::DuplicateId) !== null;
    }

    /**
     * The path of the last node of `$chain` that resolution visits below `$at`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param list<\MarkupCarve\Carve\Ast\Node> $chain
     * @param string $at
     */
    private function last(Node $tree, array $chain, string $at): ?string
    {
        $found = (new TypedNodePaths($this->resolvedView(...)))->collect($tree, $chain);
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $moved = $found[$chain[$i]] ?? null;
            if ($moved !== null && str_starts_with($moved, $at . '/')) {
                return $moved;
            }
        }

        return null;
    }

    /**
     * C2-X-032: resolution visits the children and slots of an extension node with a renderer, or one the slots of
     * such a node hold, and its fallback otherwise.
     */
    private function resolvedView(Node $node, string $slot): bool
    {
        if (!$node instanceof BlockExtension && !$node instanceof InlineExtension || !str_contains($node->name, '.')) {
            return false;
        }

        return $this->slotView($node) ? $slot === 'fallback' : $slot === 'children' || $slot === 'slots';
    }

    private function slotView(BlockExtension|InlineExtension $node): bool
    {
        if ($this->slotViews === null) {
            $this->slotViews = new WeakMap();
            foreach ((new NodeWalker($this->moves->tree ?? $node))->walk() as $inside) {
                if (!$inside instanceof BlockExtension && !$inside instanceof InlineExtension) {
                    continue;
                }
                if (!isset($this->slotViews[$inside]) && !isset($this->rendered[$inside->name . "\0" . $inside->version])) {
                    continue;
                }
                $this->slotViews[$inside] = true;
                foreach ($inside->slots->items ?? [] as $list) {
                    foreach ($list as $held) {
                        if ($held instanceof BlockExtension || $held instanceof InlineExtension) {
                            $this->slotViews[$held] = true;
                        }
                    }
                }
            }
        }

        return isset($this->slotViews[$node]);
    }
}
