<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ClaimMoves;
use WeakMap;

/**
 * The paths of parse findings once the claim pass ran (C2-X-005). A claim replaces its node in place, so a path
 * outside every claimed node and the path of a claimed node stay; a node below a claimed node takes the path of its
 * last stand-in inside the extension node, and none when the transform dropped it.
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
     * @param \MarkupCarve\Carve\Ast\Node $root The tree before the claims.
     * @param \MarkupCarve\Carve\Extension\ClaimMoves $moves
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $paths The finding targets' paths in that tree.
     */
    public function __construct(Node $root, private ClaimMoves $moves, private WeakMap $paths)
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
        $path = $this->paths[$target];
        $tree = $this->moves->tree;
        foreach ($this->claimed as $at) {
            if ($path === $at) {
                // The engine finds duplicate ids after the claims, on the extension node that took the id; any other
                // finding names the node the claim replaced.
                return $code === DiagnosticCode::DuplicateId ? $path : null;
            }
            if ($tree === null || !str_starts_with($path, $at . '/')) {
                continue;
            }
            $chain = $this->moves->chain($target);
            $found = (new TypedNodePaths(skipFallbacks: true))->collect($tree, $chain);
            for ($i = count($chain) - 1; $i >= 0; $i--) {
                $moved = $found[$chain[$i]] ?? null;
                if ($moved !== null && str_starts_with($moved, $at . '/')) {
                    return $moved;
                }
            }

            return null;
        }

        return $path;
    }
}
