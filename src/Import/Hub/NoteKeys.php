<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Import\ReferenceKeys;

/**
 * The keys of imported notes and of the references to them.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class NoteKeys
{
    /**
     * The slots of imported nodes that can hold a note, in source order.
     *
     * @var array<string>
     */
    private const SLOTS = ['title', 'children', 'caption', 'base', 'annotation', 'longDescription', 'pairs'];

    /**
     * A blank Djot label has no carrier; no Djot label holds `]`, and `respell` replaces it.
     */
    public static function djot(string $label): string
    {
        return $label === '' ? ']' : $label;
    }

    /**
     * C2-M-091: a note whose key no Carve label can hold takes its number as the key, or the next free one (carve#7491).
     *
     * @param array<DecodedValue> $children
     *
     * @return array<DecodedValue>
     */
    public static function respell(array $children): array
    {
        $notes = self::notes($children);
        if (array_filter(array_keys($notes), static fn (int|string $key): bool => !self::isSpellable((string)$key)) === []) {
            return $children;
        }
        $respelled = [];
        $last = 0;
        foreach (self::numbers($children, $notes) as $key => $number) {
            if (self::isSpellable((string)$key)) {
                continue;
            }
            $last = max($last + 1, $number);
            while (array_key_exists((string)$last, $notes)) {
                $last++;
            }
            $respelled[$key] = (string)$last;
        }
        self::rename($children, $respelled);

        return $children;
    }

    /**
     * Puts the number of its note on each reference.
     *
     * @param array<DecodedValue> $children
     */
    public static function numberReferences(array &$children): void
    {
        $notes = self::notes($children);
        if ($notes !== []) {
            $fields = [];
            foreach (self::numbers($children, $notes) as $key => $number) {
                $fields['footnote_ref'][$key] = ['number' => $number];
            }
            self::put($children, $fields);
        }
    }

    /**
     * @param array<DecodedValue> $children
     *
     * @return array<array<DecodedValue>> The notes by key.
     */
    private static function notes(array $children): array
    {
        $notes = [];
        foreach ($children as $node) {
            if (is_array($node) && ($node['type'] ?? null) === 'footnote' && is_string($node['key'] ?? null)) {
                $notes[$node['key']] = $node;
            }
        }

        return $notes;
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param array<string> $keys The new key of each renamed one.
     */
    public static function rename(array &$nodes, array $keys): void
    {
        $fields = [];
        foreach ($keys as $old => $key) {
            $fields['footnote'][$old] = $fields['footnote_ref'][$old] = ['key' => $key];
        }
        self::put($nodes, $fields);
    }

    /**
     * Puts the fields of `$fields[type][key]` on each note and note reference in the nodes' slots.
     *
     * @param array<DecodedValue> $nodes
     * @param array<string, array<array<string, string|int>>> $fields
     */
    private static function put(array &$nodes, array $fields): void
    {
        foreach ($nodes as &$node) {
            if (!is_array($node)) {
                continue;
            }
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';
            $key = $node['key'] ?? null;
            if (is_string($key) && isset($fields[$type][$key])) {
                $node = $fields[$type][$key] + $node;
            }
            foreach (self::SLOTS as $slot) {
                if (!is_array($node[$slot] ?? null)) {
                    continue;
                }
                if (isset($node[$slot]['type'])) {
                    $single = [$node[$slot]];
                    self::put($single, $fields);
                    $node[$slot] = $single[0];
                } else {
                    self::put($node[$slot], $fields);
                }
            }
        }
        unset($node);
    }

    /**
     * C2-B-082, C2-I-077: a footnote label holds no unescaped bracket and no line comment.
     */
    private static function isSpellable(string $key): bool
    {
        $line = '[^' . $key . ']: x';
        $length = strlen($line);

        return (LineShapes::footnoteDef($line, 0, $length)['content'] ?? null) === $length - 1 && !ReferenceKeys::holdsComment($key);
    }

    /**
     * The number of each note key; a note without a call comes after the called ones.
     *
     * @param array<DecodedValue> $children
     * @param array<array<DecodedValue>> $notes The notes by key.
     *
     * @return array<int>
     */
    private static function numbers(array $children, array $notes): array
    {
        $numbers = [];
        $last = 0;
        $flow = array_filter($children, static fn (mixed $node): bool => !is_array($node) || ($node['type'] ?? null) !== 'footnote');
        $called = self::number($flow, $notes, $numbers, $last);
        foreach ([null, ...array_keys($notes)] as $key) {
            if ($key !== null && !isset($numbers[$key])) {
                $numbers[$key] = ++$last;
                $called[] = $key;
            }
            for ($at = 0; isset($called[$at]); $at++) {
                array_push($called, ...self::number([['children' => $notes[$called[$at]]['children'] ?? null]], $notes, $numbers, $last));
            }
            $called = [];
        }

        return $numbers;
    }

    /**
     * Numbers the notes first called in `$nodes`, also in titles and captions, and returns their keys.
     *
     * @param array<DecodedValue> $nodes
     * @param array<array<DecodedValue>> $notes
     * @param array<int> $numbers
     * @param int $last
     *
     * @return array<string|int>
     */
    private static function number(array $nodes, array $notes, array &$numbers, int &$last): array
    {
        $called = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';
            $key = $node['key'] ?? null;
            if ($type === 'inline_footnote') {
                $last++;
            } elseif ($type === 'footnote_ref' && is_string($key) && isset($notes[$key]) && !isset($numbers[$key])) {
                $numbers[$key] = ++$last;
                $called[] = $key;
            }
            foreach (self::SLOTS as $slot) {
                $inner = $node[$slot] ?? null;
                if (is_array($inner)) {
                    array_push($called, ...self::number(isset($inner['type']) ? [$inner] : $inner, $notes, $numbers, $last));
                }
            }
        }

        return $called;
    }
}
