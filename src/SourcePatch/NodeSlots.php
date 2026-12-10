<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * The node slots of an encoded node (`TreeEncoder` arrays), found by shape: a member that holds a node or a list of
 * nodes, also inside non-node records such as `metadata`. Opaque `data` and `props` are not slots (C2-A-024).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class NodeSlots
{
    /**
     * @var array<string, true>
     */
    private const OPAQUE = ['data' => true, 'props' => true, 'attrs' => true, 'pos' => true];

    /**
     * @param array<array-key, Json> $node
     *
     * @return array<string, array{array<int, array<array-key, Json>>, bool}> Each slot path with its nodes and whether it
     *   holds one node.
     */
    public function of(array $node): array
    {
        $out = [];
        $this->collect($node, '', $out);

        return $out;
    }

    /**
     * @param array<array-key, Json> $node
     * @param string $step
     * @param array<int, array<array-key, Json>> $nodes
     * @param bool $single
     *
     * @return array<array-key, Json>
     */
    public function with(array $node, string $step, array $nodes, bool $single): array
    {
        $keys = explode('/', $step);
        $key = array_shift($keys);
        if ($keys === []) {
            $node[$key] = $single ? $nodes[0] : $nodes;

            return $node;
        }
        $inner = $node[$key] ?? [];
        $node[$key] = is_array($inner) ? $this->with($inner, implode('/', $keys), $nodes, $single) : $inner;

        return $node;
    }

    /**
     * @param array<array-key, Json> $value
     */
    public function isNode(array $value): bool
    {
        return is_string($value['type'] ?? null);
    }

    /**
     * @param array<array-key, Json> $list
     *
     * @return array<int, array<array-key, Json>> The members that are records or lists, in order.
     */
    public function records(array $list): array
    {
        $out = [];
        foreach ($list as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param array<array-key, Json> $value
     */
    private function isNodeList(array $value): bool
    {
        if ($value === [] || !array_is_list($value)) {
            return false;
        }
        $first = $value[0];

        return is_array($first) && $this->isNode($first);
    }

    /**
     * @param array<array-key, Json> $record
     * @param string $prefix
     * @param array<string, array{array<int, array<array-key, Json>>, bool}> $out
     */
    private function collect(array $record, string $prefix, array &$out): void
    {
        foreach ($record as $key => $value) {
            if (!is_array($value) || ($prefix === '' && isset(self::OPAQUE[$key]))) {
                continue;
            }
            $step = $prefix . str_replace('/', '~1', (string)$key);
            if ($this->isNode($value)) {
                $out[$step] = [[$value], true];
            } elseif ($this->isNodeList($value)) {
                $out[$step] = [$this->records($value), false];
            } elseif (!array_is_list($value) || $value === []) {
                $this->collect($value, $step . '/', $out);
            }
        }
    }
}
