<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use MarkupCarve\Carve\Generated\Tables;
use stdClass;

/**
 * The semantic view of an encoded tree for a merge: no geometry, no derived result fields (C2-A-162), and adjacent
 * equal text runs as one (C2-A-040). Node slots come from `node-slots.json`.
 *
 * @internal
 */
final class SemanticTree
{
    /**
     * @var array<string, array<string>>|null
     */
    private static ?array $slots = null;

    /**
     * @param \stdClass|array<mixed>|string|float|int|bool|null $value
     * @param bool $node
     * @param array<string> $paths
     *
     * @return \stdClass|array<mixed>|string|float|int|bool|null
     */
    public static function of(
        stdClass|array|string|float|int|bool|null $value,
        bool $node = false,
        array $paths = [],
    ): stdClass|array|string|float|int|bool|null {
        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                $items[] = self::of(JsonValue::item($item), $node, $paths);
            }

            return $node ? self::coalesced($items) : $items;
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        $type = $node ? ($value->type ?? null) : null;
        $slots = is_string($type) ? (self::slots()[$type] ?? []) : $paths;
        $copy = [];
        foreach (get_object_vars($value) as $key => $child) {
            $key = (string)$key;
            if (is_string($type) && self::omitted($key, $type, $value)) {
                continue;
            }
            [$isNode, $nested] = self::slotPath($slots, $key);
            $copy[$key] = self::of(JsonValue::item($child), $isNode, $nested);
        }

        return (object)$copy;
    }

    /**
     * Whether a revision keeps every text anchor of a base run whose soft breaks it removed.
     *
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $base
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $revision
     *
     * @return array<int, null|bool|int|float|string|array<mixed>|\stdClass>
     */
    public static function bridged(array $base, array $revision): array
    {
        $joined = $revision[0] ?? null;
        if (count($revision) !== 1 || count($base) < 3 || count($base) % 2 === 0 || !self::isText($joined)) {
            return $revision;
        }
        $pieces = [];
        foreach ($base as $at => $item) {
            if ($at % 2 === 1 ? !self::isBreak($item) : !self::joinable($joined, $item)) {
                return $revision;
            }
            if ($at % 2 === 0) {
                $pieces[] = $item;
            }
        }
        $value = '';
        foreach ($pieces as $piece) {
            $value .= self::textValue($piece);
        }

        return ($joined instanceof stdClass ? ($joined->value ?? null) : null) === $value ? $pieces : $revision;
    }

    /**
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $items
     *
     * @return array<null|bool|int|float|string|array<mixed>|\stdClass>
     */
    public static function coalesced(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $last = $result === [] ? null : $result[count($result) - 1];
            if ($last instanceof stdClass && $item instanceof stdClass && self::joinable($last, $item)) {
                $merged = clone $last;
                $merged->value = self::textValue($last) . self::textValue($item);
                $result[count($result) - 1] = $merged;

                continue;
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param \stdClass|array<mixed>|string|float|int|bool|null $last
     * @param \stdClass|array<mixed>|string|float|int|bool|null $next
     */
    private static function joinable(stdClass|array|string|float|int|bool|null $last, stdClass|array|string|float|int|bool|null $next): bool
    {
        if (!$last instanceof stdClass || !$next instanceof stdClass || !self::isText($last) || !self::isText($next)) {
            return false;
        }
        $left = get_object_vars($last);
        $right = get_object_vars($next);
        unset($left['value'], $right['value']);
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !JsonValue::equal(JsonValue::item($value), JsonValue::item($right[$key]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \stdClass|array<mixed>|string|float|int|bool|null $value
     */
    private static function isText(stdClass|array|string|float|int|bool|null $value): bool
    {
        return $value instanceof stdClass && ($value->type ?? null) === 'text';
    }

    /**
     * @param \stdClass|array<mixed>|string|float|int|bool|null $value
     */
    private static function isBreak(stdClass|array|string|float|int|bool|null $value): bool
    {
        $type = $value instanceof stdClass ? ($value->type ?? null) : null;

        return $type === 'soft_break' || $type === 'hard_break';
    }

    /**
     * @param \stdClass|array<mixed>|string|float|int|bool|null $value
     */
    private static function textValue(stdClass|array|string|float|int|bool|null $value): string
    {
        $text = $value instanceof stdClass ? ($value->value ?? '') : '';

        return is_scalar($text) ? (string)$text : '';
    }

    private static function omitted(string $key, string $type, stdClass $node): bool
    {
        if ($key === 'pos' || $key === 'segments' || $key === 'srcByteLength') {
            return true;
        }
        $when = Tables::AST_RESULTS[$type][$key] ?? null;

        return $when === '' || ($when === 'reference use' && property_exists($node, 'key'));
    }

    /**
     * @param array<string> $paths
     * @param string $key
     *
     * @return array{bool, array<string>} Whether the member is a node slot, and the slot paths inside it.
     */
    private static function slotPath(array $paths, string $key): array
    {
        $nested = [];
        foreach ($paths as $path) {
            if (str_starts_with($path, $key . '.')) {
                $nested[] = substr($path, strlen($key) + 1);
            } elseif (str_starts_with($path, '*.')) {
                $nested[] = substr($path, 2);
            }
        }

        return [in_array($key, $paths, true) || in_array('*', $paths, true), $nested];
    }

    /**
     * Whether `$type` names a node type of `node-slots.json`.
     */
    public static function isNode(string $type): bool
    {
        return isset(self::slots()[$type]);
    }

    /**
     * @return array<string, array<string>>
     */
    private static function slots(): array
    {
        if (self::$slots === null) {
            $file = dirname(__DIR__, 2) . '/spec/data/node-slots.json';
            $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $nodes = is_array($data) && is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
            self::$slots = [];
            foreach ($nodes as $type => $paths) {
                self::$slots[(string)$type] = is_array($paths) ? array_values(array_filter($paths, 'is_string')) : [];
            }
        }

        return self::$slots;
    }
}
