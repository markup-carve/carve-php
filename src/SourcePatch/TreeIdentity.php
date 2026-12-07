<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TreeEquality;
use stdClass;

/**
 * Host identities (`carve.identity`, C2-A-227) on encoded trees: dropped for comparison, and carried from a snapshot to
 * a reparse through a matched parent and one-to-one child slots.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class TreeIdentity
{
    /**
     * @var string
     */
    private const KEY = 'carve.identity';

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
        $extensions = $document['extensions'] ?? null;
        if (is_array($extensions)) {
            $kept = [];
            foreach ($extensions as $entry) {
                if (!$this->isDeclaration($entry)) {
                    $kept[] = $entry;
                }
            }
            if ($kept === []) {
                unset($document['extensions']);
            } else {
                $document['extensions'] = $kept;
            }
        }

        return $this->drop($document);
    }

    /**
     * @param array<array-key, Json> $node
     *
     * @return array<array-key, Json>
     */
    public function drop(array $node): array
    {
        if (is_array($node['data'] ?? null)) {
            unset($node['data'][self::KEY]);
            if ($node['data'] === []) {
                unset($node['data']);
            }
        }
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

        return (string)json_encode($this->stripped($this->drop($node)), $flags);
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
        $declaration = null;
        foreach (is_array($snapshot['extensions'] ?? null) ? $snapshot['extensions'] : [] as $entry) {
            if ($this->isDeclaration($entry)) {
                $declaration = $entry;

                break;
            }
        }
        if ($declaration === null) {
            return $actual;
        }
        $extensions = is_array($actual['extensions'] ?? null) ? $actual['extensions'] : [];
        if (!$this->declares($extensions)) {
            $extensions[] = $declaration;
            $actual['extensions'] = $extensions;
        }

        return $this->carryNode($snapshot, $actual);
    }

    /**
     * @param array<array-key, Json> $extensions
     */
    private function declares(array $extensions): bool
    {
        foreach ($extensions as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === self::KEY) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $entry
     */
    private function isDeclaration(stdClass|array|string|float|int|bool|null $entry): bool
    {
        return is_array($entry) && ($entry['name'] ?? null) === self::KEY && ($entry['version'] ?? null) === '1';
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
        $identity = is_array($base['data'] ?? null) ? ($base['data'][self::KEY] ?? null) : null;
        if ($identity !== null) {
            $data = is_array($actual['data'] ?? null) ? $actual['data'] : [];
            $data[self::KEY] = $identity;
            $actual['data'] = $data;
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
