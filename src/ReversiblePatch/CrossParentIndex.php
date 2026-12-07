<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * Finds removal and addition records that describe one node moved to another parent: its semantic key is unique in
 * both trees and keeps its node type.
 *
 * @internal
 */
final class CrossParentIndex
{
    /**
     * @var array<string, int>
     */
    private array $oldCounts = [];

    /**
     * @var array<string, int>
     */
    private array $newCounts = [];

    /**
     * @var array<string, \MarkupCarve\Carve\ReversiblePatch\LocatedNode>
     */
    private array $oldByPath = [];

    /**
     * @var array<string, \MarkupCarve\Carve\ReversiblePatch\LocatedNode>
     */
    private array $newByKey = [];

    /**
     * @var array<string, \MarkupCarve\Carve\ReversiblePatch\TreeChange>
     */
    private array $additions = [];

    /**
     * @var array<int, true> Object ids of the records the moves replace.
     */
    private array $replaced = [];

    /**
     * @param array<\MarkupCarve\Carve\ReversiblePatch\LocatedNode> $oldNodes
     * @param array<\MarkupCarve\Carve\ReversiblePatch\LocatedNode> $newNodes
     * @param array<\MarkupCarve\Carve\ReversiblePatch\TreeChange> $changes
     * @param array<string, string> $paired Later-tree path to the earlier-tree path it was compared with.
     */
    public function __construct(
        array $oldNodes,
        array $newNodes,
        private readonly array $changes,
        private readonly array $paired,
    ) {
        foreach ($oldNodes as $node) {
            $this->oldCounts[$node->key] = ($this->oldCounts[$node->key] ?? 0) + 1;
            $this->oldByPath[$node->path] = $node;
        }
        foreach ($newNodes as $node) {
            $this->newCounts[$node->key] = ($this->newCounts[$node->key] ?? 0) + 1;
            $this->newByKey[$node->key] = $node;
        }
        foreach ($changes as $change) {
            if ($change->kind === TreeChangeKind::Added) {
                $this->additions[$change->path] = $change;
            }
        }
    }

    /**
     * @return array<array{
     *     \MarkupCarve\Carve\ReversiblePatch\LocatedNode,
     *     \MarkupCarve\Carve\ReversiblePatch\LocatedNode,
     * }> Earlier and later node per move.
     */
    public function moves(): array
    {
        $moved = [];
        foreach ($this->changes as $change) {
            $pair = $this->pair($change);
            if ($pair === null) {
                continue;
            }
            [$old, $next, $addition] = $pair;
            $this->replaced[spl_object_id($change)] = true;
            $this->replaced[spl_object_id($addition)] = true;
            $moved[] = [$old, $next];
        }

        return $moved;
    }

    /**
     * @return array<\MarkupCarve\Carve\ReversiblePatch\TreeChange> The records no move replaces.
     */
    public function remaining(): array
    {
        return array_values(array_filter($this->changes, fn (TreeChange $change): bool => !isset($this->replaced[spl_object_id($change)])));
    }

    /**
     * @return array{
     *     \MarkupCarve\Carve\ReversiblePatch\LocatedNode,
     *     \MarkupCarve\Carve\ReversiblePatch\LocatedNode,
     *     \MarkupCarve\Carve\ReversiblePatch\TreeChange,
     * }|null
     */
    private function pair(TreeChange $change): ?array
    {
        if ($change->kind !== TreeChangeKind::Removed) {
            return null;
        }
        $old = $this->oldByPath[$change->path] ?? null;
        if ($old === null || ($this->oldCounts[$old->key] ?? 0) !== 1 || ($this->newCounts[$old->key] ?? 0) !== 1) {
            return null;
        }
        $next = $this->newByKey[$old->key] ?? null;
        if ($next === null || $next->type !== $old->type) {
            return null;
        }
        // Compare the paired parents, not their paths: reordered parents can share a path.
        if (($this->paired[$next->parent()] ?? null) === $old->parent()) {
            return null;
        }
        $addition = $this->additions[$next->path] ?? null;

        return $addition === null ? null : [$old, $next, $addition];
    }
}
