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
        $title = $titled && property_exists($node, 'title') ? $node->title : null;
        if (is_array($title) || is_object($title)) {
            $this->collect($title, $path . '/title', '');
        }
        $children = property_exists($node, 'children') ? $node->{'children'} : null;
        foreach (is_array($children) ? $children : [] as $at => $child) {
            if ($child instanceof Node) {
                $this->found[] = [$child, $path . '/children/' . $at];
            }
        }
        foreach ($others as $key) {
            $value = $node->{$key};
            if (is_array($value) || (is_object($value) && !$value instanceof UnitEnum)) {
                $this->collect($value, $path . '/' . $key, $key);
            }
        }
    }

    /**
     * @param object|array<array-key, mixed> $value
     * @param string $path
     * @param string $key The name of the slot or map that holds `$value`.
     */
    private function collect(object|array $value, string $path, string $key): void
    {
        if ($value instanceof Node) {
            $this->found[] = [$value, $path];

            return;
        }
        $members = $this->members($value);
        foreach ($this->ordered($members, $key) as $name) {
            $item = $members[$name];
            if (is_array($item) || (is_object($item) && !$item instanceof UnitEnum)) {
                $this->collect($item, $path . '/' . $this->escape((string)$name), (string)$name);
            }
        }
    }

    /**
     * The JSON members of a slot value: a list or map as it is, a value object by its fields or its `items` map.
     *
     * @param object|array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function members(object|array $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $fields = get_object_vars($value);

        return isset($fields['items']) && is_array($fields['items']) && count($fields) === 1 ? $fields['items'] : $fields;
    }

    /**
     * Metadata slots in their table order; metadata field maps by code point, as carve-js visits them.
     *
     * @param array<array-key, mixed> $value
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
