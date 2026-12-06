<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * The node slots of an encoded node (`TreeEncoder` arrays), found by shape: a member that holds a node or a list of
 * nodes, also inside non-node records such as `metadata`. Opaque `data` and `props` are not slots (C2-A-024).
 *
 * @internal
 */
final class NodeSlots
{
    /**
     * @var array<string, true>
     */
    private const OPAQUE = ['data' => true, 'props' => true, 'attrs' => true, 'pos' => true];

    /**
     * @param array<mixed> $node
     *
     * @return array<string, array{array<int, array<mixed>>, bool}> Each slot path with its nodes and whether it
     *   holds one node.
     */
    public static function of(array $node): array
    {
        $out = [];
        self::collect($node, '', $out);

        return $out;
    }

    /**
     * @param array<mixed> $node
     * @param string $step
     * @param array<int, array<mixed>> $nodes
     * @param bool $single
     *
     * @return array<mixed>
     */
    public static function with(array $node, string $step, array $nodes, bool $single): array
    {
        $keys = explode('/', $step);
        $key = array_shift($keys);
        if ($keys === []) {
            $node[$key] = $single ? $nodes[0] : $nodes;

            return $node;
        }
        $inner = $node[$key] ?? [];
        $node[$key] = is_array($inner) ? self::with($inner, implode('/', $keys), $nodes, $single) : $inner;

        return $node;
    }

    /**
     * @param array<mixed> $value
     */
    public static function isNode(array $value): bool
    {
        return is_string($value['type'] ?? null);
    }

    /**
     * @param array<mixed> $record
     * @param string $prefix
     * @param array<string, array{array<int, array<mixed>>, bool}> $out
     */
    private static function collect(array $record, string $prefix, array &$out): void
    {
        foreach ($record as $key => $value) {
            if (!is_array($value) || ($prefix === '' && isset(self::OPAQUE[$key]))) {
                continue;
            }
            $step = $prefix . str_replace('/', '~1', (string)$key);
            if (self::isNode($value)) {
                $out[$step] = [[$value], true];
            } elseif ($value !== [] && array_is_list($value) && is_array($value[0]) && self::isNode($value[0])) {
                $out[$step] = [array_values(array_filter($value, 'is_array')), false];
            } elseif (!array_is_list($value) || $value === []) {
                self::collect($value, $step . '/', $out);
            }
        }
    }
}
