<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use Generator;
use MarkupCarve\Carve\Node;

/**
 * Every table of a tree with its JSON pointer, in source order: the slots of `node-slots.json`, a title first
 * (C2-A-024, C2-A-025).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * Per node type, the first step of each slot path and its rank.
     *
     * @var array<string, array<string, int>>|null
     */
    private static ?array $slotRanks = null;

    /**
     * The slot nodes of the node being opened, in source order.
     *
     * @var array<array{0: \MarkupCarve\Carve\Node, 1: string}>
     */
    private array $found = [];

    /**
     * @param \MarkupCarve\Carve\Node $root
     *
     * @return \Generator<int, array{0: \MarkupCarve\Carve\Node, 1: string}>
     */
    public function tables(Node $root): Generator
    {
        $stack = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($node->type === 'table') {
                yield [$node, $path];
            }
            $this->found = [];
            $this->slots($node, $path);
            for ($at = count($this->found) - 1; $at >= 0; $at--) {
                $stack[] = $this->found[$at];
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param string $path
     */
    private function slots(Node $node, string $path): void
    {
        $ranks = $this->ranks($node->type);
        $title = $node->f['title'] ?? null;
        if (isset($ranks['title']) && ($title instanceof Node || is_array($title))) {
            $this->collect($title, $path . '/title', '');
        }
        foreach ($node->children ?? [] as $at => $child) {
            $this->found[] = [$child, $path . '/children/' . $at];
        }
        $keys = [];
        $values = [];
        foreach ($node->f as $key => $value) {
            if ($key !== 'title' && $key !== 'children' && isset($ranks[$key]) && (is_array($value) || $value instanceof Node)) {
                $keys[$key] = $ranks[$key];
                $values[$key] = $value;
            }
        }
        asort($keys);
        foreach (array_keys($keys) as $key) {
            $this->collect($values[$key], $path . '/' . $this->escape((string)$key), (string)$key);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node|array<array-key, DecodedValue> $value
     * @param string $path
     * @param string $key The name of the slot or map that holds `$value`.
     */
    private function collect(Node|array $value, string $path, string $key): void
    {
        if ($value instanceof Node) {
            $this->found[] = [$value, $path];

            return;
        }
        foreach ($this->ordered($value, $key) as $name) {
            $item = $value[$name];
            if ($item instanceof Node || is_array($item)) {
                $this->collect($item, $path . '/' . $this->escape((string)$name), (string)$name);
            }
        }
    }

    /**
     * Metadata slots in their table order; metadata field maps by code point, as carve-js visits them.
     *
     * @param array<array-key, DecodedValue> $value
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
     * @param string $type
     *
     * @return array<string, int>
     */
    private function ranks(string $type): array
    {
        if (self::$slotRanks === null) {
            $file = dirname(__DIR__, 2) . '/spec/data/node-slots.json';
            $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $nodes = is_array($data) && is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
            self::$slotRanks = [];
            foreach ($nodes as $name => $paths) {
                $ranks = [];
                foreach (is_array($paths) ? $paths : [] as $slot) {
                    if (is_string($slot)) {
                        $ranks[explode('.', $slot)[0]] ??= count($ranks);
                    }
                }
                self::$slotRanks[(string)$name] = $ranks;
            }
        }

        return self::$slotRanks[$type] ?? [];
    }

    private function escape(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }
}
