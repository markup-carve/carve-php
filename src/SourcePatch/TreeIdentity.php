<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * Host identities (`carve.identity`, C2-A-227) on encoded trees: dropped for comparison, and carried from a snapshot to
 * a reparse through a matched parent and one-to-one child slots.
 *
 * @internal
 */
final class TreeIdentity
{
    /**
     * @var string
     */
    private const KEY = 'carve.identity';

    /**
     * Host ids may be added after parsing, but no other snapshot field may change.
     *
     * @param array<mixed> $document
     *
     * @return array<mixed>
     */
    public static function free(array $document): array
    {
        $extensions = $document['extensions'] ?? null;
        if (is_array($extensions)) {
            $kept = array_values(array_filter($extensions, static fn (mixed $entry): bool => !self::isDeclaration($entry)));
            if ($kept === []) {
                unset($document['extensions']);
            } else {
                $document['extensions'] = $kept;
            }
        }

        return self::drop($document);
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    public static function drop(array $node): array
    {
        if (is_array($node['data'] ?? null)) {
            unset($node['data'][self::KEY]);
            if ($node['data'] === []) {
                unset($node['data']);
            }
        }
        foreach (NodeSlots::of($node) as $step => [$children, $single]) {
            $node = NodeSlots::with($node, $step, array_map(self::drop(...), $children), $single);
        }

        return $node;
    }

    /**
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    public static function sameWithout(array $a, array $b): bool
    {
        return TreeEquality::equal(self::drop($a), self::drop($b));
    }

    /**
     * A key two nodes share when they are equal without identities, geometry and derived results.
     *
     * @param array<mixed> $node
     */
    public static function comparisonKey(array $node): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        return (string)json_encode(self::stripped(self::drop($node)), $flags);
    }

    /**
     * C2-A-227: the reparse with the snapshot's identities where a parent matched and the child slots pair one-to-one.
     *
     * @param array<mixed> $snapshot
     * @param array<mixed> $actual
     *
     * @return array<mixed>
     */
    public static function carried(array $snapshot, array $actual): array
    {
        $declaration = null;
        foreach (is_array($snapshot['extensions'] ?? null) ? $snapshot['extensions'] : [] as $entry) {
            if (self::isDeclaration($entry)) {
                $declaration = $entry;

                break;
            }
        }
        if ($declaration === null) {
            return $actual;
        }
        $extensions = is_array($actual['extensions'] ?? null) ? $actual['extensions'] : [];
        $declared = array_filter($extensions, static fn (mixed $entry): bool => is_array($entry) && ($entry['name'] ?? null) === self::KEY);
        if ($declared === []) {
            $extensions[] = $declaration;
            $actual['extensions'] = $extensions;
        }

        return self::carryNode($snapshot, $actual);
    }

    private static function isDeclaration(mixed $entry): bool
    {
        return is_array($entry) && ($entry['name'] ?? null) === self::KEY && ($entry['version'] ?? null) === '1';
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function stripped(array $node): array
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        unset($node['pos'], $node['segments'], $node['srcByteLength']);
        foreach (Tables::AST_RESULTS[$type] ?? [] as $field => $when) {
            if ($when === '' || ($when === 'reference use' && array_key_exists('key', $node))) {
                unset($node[$field]);
            }
        }
        foreach (NodeSlots::of($node) as $step => [$children, $single]) {
            $node = NodeSlots::with($node, $step, array_map(self::stripped(...), $children), $single);
        }

        return $node;
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $actual
     *
     * @return array<mixed>
     */
    public static function carryNode(array $base, array $actual): array
    {
        if (($base['type'] ?? null) !== ($actual['type'] ?? null)) {
            return $actual;
        }
        $identity = is_array($base['data'] ?? null) ? ($base['data'][self::KEY] ?? null) : null;
        if ($identity !== null) {
            $data = is_array($actual['data'] ?? null) ? $actual['data'] : [];
            $data[self::KEY] = $identity;
            $actual['data'] = $data;
        }
        $slots = NodeSlots::of($actual);
        foreach (NodeSlots::of($base) as $step => [$children]) {
            if (isset($slots[$step])) {
                [$changed, $single] = $slots[$step];
                $actual = NodeSlots::with($actual, $step, (new SlotCarry($children, $changed))->carried(), $single);
            }
        }

        return $actual;
    }
}
