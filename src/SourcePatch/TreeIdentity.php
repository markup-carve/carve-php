<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreeNumbers;

/**
 * Host node ids (C2-A-224, C2-A-227) on encoded trees: dropped for comparison, and carried from a snapshot to a reparse
 * through a matched parent and one-to-one child slots.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class TreeIdentity
{
    public function __construct(private readonly NodeSlots $slots = new NodeSlots())
    {
    }

    /**
     * Host ids may be added after parsing, but no other snapshot field may change.
     *
     * @param array<array-key, Json> $document
     *
     * @return array<array-key, Json>
     */
    public function free(array $document): array
    {
        return $this->drop($document);
    }

    /**
     * @param array<array-key, Json> $node
     *
     * @return array<array-key, Json>
     */
    public function drop(array $node): array
    {
        unset($node['id']);
        foreach ($this->slots->of($node) as $step => [$children, $single]) {
            $node = $this->slots->with($node, $step, array_map($this->drop(...), $children), $single);
        }

        return $node;
    }

    /**
     * @param array<array-key, Json> $a
     * @param array<array-key, Json> $b
     */
    public function sameWithout(array $a, array $b): bool
    {
        return TreeEquality::equal($this->drop($a), $this->drop($b));
    }

    /**
     * A key two nodes share when they are equal without identities, geometry and derived results.
     *
     * @param array<array-key, Json> $node
     */
    public function comparisonKey(array $node): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        return (string)(new TreeNumbers())->encode($this->stripped($this->drop($node)), $flags, DeepJson::DEPTH);
    }

    /**
     * C2-A-227: the reparse with the snapshot's identities where a parent matched and the child slots pair one-to-one.
     *
     * @param array<array-key, Json> $snapshot
     * @param array<array-key, Json> $actual
     *
     * @return array<array-key, Json>
     */
    public function carried(array $snapshot, array $actual): array
    {
        return $this->holds($snapshot) ? $this->carryNode($snapshot, $actual) : $actual;
    }

    /**
     * Whether the node or a node of its slots carries an `id`.
     *
     * @param array<array-key, Json> $node
     */
    private function holds(array $node): bool
    {
        if (is_string($node['id'] ?? null)) {
            return true;
        }
        foreach ($this->slots->of($node) as [$children]) {
            foreach ($children as $child) {
                if ($this->holds($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<array-key, Json> $node
     *
     * @return array<array-key, Json>
     */
    private function stripped(array $node): array
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        unset($node['pos'], $node['segments'], $node['srcByteLength']);
        foreach (Tables::AST_RESULTS[$type] ?? [] as $field => $when) {
            if ($when === '' || ($when === 'reference use' && array_key_exists('key', $node))) {
                unset($node[$field]);
            }
        }
        foreach ($this->slots->of($node) as $step => [$children, $single]) {
            $node = $this->slots->with($node, $step, array_map($this->stripped(...), $children), $single);
        }

        return $node;
    }

    /**
     * @param array<array-key, Json> $base
     * @param array<array-key, Json> $actual
     *
     * @return array<array-key, Json>
     */
    public function carryNode(array $base, array $actual): array
    {
        if (($base['type'] ?? null) !== ($actual['type'] ?? null)) {
            return $actual;
        }
        if (is_string($base['id'] ?? null)) {
            $actual['id'] = $base['id'];
        }
        $slots = $this->slots->of($actual);
        foreach ($this->slots->of($base) as $step => [$children]) {
            if (isset($slots[$step])) {
                [$changed, $single] = $slots[$step];
                $actual = $this->slots->with($actual, $step, (new SlotCarry($this, $children, $changed))->carried(), $single);
            }
        }

        return $actual;
    }
}
