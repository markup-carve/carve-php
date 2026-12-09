<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use Generator;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use UnitEnum;

/**
 * Every table of a tree with its JSON pointer, in source order: the slots of `node-slots.json`, a title first
 * (C2-A-024, C2-A-025).
 *
 * @internal
 */
final class TableWalk
{
    /**
     * The order of the metadata slots in `node-slots.json`.
     *
     * @var array<string, int>
     */
    private const METADATA_ORDER = [
        'title' => 0,
        'subtitle' => 1,
        'bibliography' => 2,
        'headers' => 3,
        'footers' => 4,
        'abstract' => 5,
        'fields' => 6,
    ];

    /**
     * Per node kind, the first step of each slot path other than `title` and `children`, in slot order.
     *
     * @var array<string, array{0: bool, 1: array<string>}>
     */
    private static array $slots = [];

    /**
     * The slot nodes of the node being opened, in source order.
     *
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>
     */
    private array $found = [];

    /**
     * @return \Generator<int, array{0: \MarkupCarve\Carve\Ast\Generated\Table, 1: string}>
     */
    public function tables(Node $root): Generator
    {
        $stack = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($node instanceof Table) {
                yield [$node, $path];
            }
            $this->found = [];
            $this->slots($node, $path);
            for ($at = count($this->found) - 1; $at >= 0; $at--) {
                $stack[] = $this->found[$at];
            }
        }
    }

    private function slots(Node $node, string $path): void
    {
        [$titled, $others] = self::$slots[$node->type()->value] ??= $this->kindSlots($node->type()->value);
        $fields = $this->members($node);
        if ($titled && isset($fields['title'])) {
            $this->collect($fields['title'], $path . '/title', '');
        }
        $children = $fields['children'] ?? [];
        foreach (is_array($children) ? $children : [] as $at => $child) {
            if ($child instanceof Node) {
                $this->found[] = [$child, $path . '/children/' . $at];
            }
        }
        foreach ($others as $key) {
            if (isset($fields[$key])) {
                $this->collect($fields[$key], $path . '/' . $key, $key);
            }
        }
    }

    /**
     * @param object|array<array-key, object> $value
     * @param string $path
     * @param string $key The name of the slot or map that holds `$value`.
     */
    private function collect(object|array $value, string $path, string $key): void
    {
        if ($value instanceof Node) {
            $this->found[] = [$value, $path];

            return;
        }
        $members = is_array($value) ? $value : $this->members($value);
        foreach ($this->ordered($members, $key) as $name) {
            $this->collect($members[$name], $path . '/' . $this->escape((string)$name), (string)$name);
        }
    }

    /**
     * The members of a node or value object that can hold nodes: its object fields and lists or maps of objects, or
     * the entries of its `items` map. A slot of the readonly tree nests no list directly in a list, and its scalars and
     * enums hold no node.
     *
     * @return array<array-key, object|array<array-key, object>>
     */
    private function members(object $value): array
    {
        $fields = get_object_vars($value);
        $items = $fields['items'] ?? null;
        if (count($fields) === 1 && is_array($items)) {
            $fields = $items;
        }
        $members = [];
        foreach ($fields as $name => $field) {
            if (is_object($field) && !$field instanceof UnitEnum) {
                $members[$name] = $field;
            } elseif (is_array($field)) {
                $objects = [];
                foreach ($field as $at => $entry) {
                    if (is_object($entry) && !$entry instanceof UnitEnum) {
                        $objects[$at] = $entry;
                    }
                }
                $members[$name] = $objects;
            }
        }

        return $members;
    }

    /**
     * Metadata slots in their table order; metadata field maps by code point, as carve-js visits them.
     *
     * @param array<array-key, object|array<array-key, object>> $value
     * @param string $key
     *
     * @return array<int|string>
     */
    private function ordered(array $value, string $key): array
    {
        $names = array_keys($value);
        if ($key === 'metadata') {
            $rank = static fn (int|string $name): int => self::METADATA_ORDER[$name] ?? 99;
            usort($names, static fn (int|string $a, int|string $b): int => $rank($a) <=> $rank($b));
        } elseif (($key === 'fields' || $key === 'value') && !array_is_list($value)) {
            usort($names, static fn (int|string $a, int|string $b): int => strcmp((string)$a, (string)$b));
        }

        return $names;
    }

    /**
     * Whether the kind has a `title` slot, and the first steps of its other slots but `children`, in slot order.
     *
     * @return array{0: bool, 1: array<string>}
     */
    private function kindSlots(string $kind): array
    {
        $firsts = [];
        foreach (NodeSlotOrder::BY_KIND[$kind] ?? [] as $slot) {
            $firsts[explode('.', $slot)[0]] = true;
        }
        $titled = isset($firsts['title']);
        unset($firsts['title'], $firsts['children']);

        return [$titled, array_keys($firsts)];
    }

    private function escape(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }
}
