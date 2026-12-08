<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The writer reads node kinds as `NodeType` cases. A decoded JSON tree from outside the writer spells them as strings;
 * this turns them into cases once, at the entry, and drops each node `id`, which the writer ignores (C2-A-228).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class Kinds
{
    /**
     * Payload fields hold JSON, never nodes, as `TreeDecoder` reads them.
     *
     * @var array<string, true>
     */
    private const OPAQUE = [
        'data' => true,
        'props' => true,
        'payload' => true,
        'source' => true,
        'resources' => true,
        'extensions' => true,
    ];

    /**
     * The kind of a decoded node, null for anything else.
     */
    public static function of(mixed $node): ?NodeType
    {
        if ($node instanceof Node) {
            return $node->type();
        }

        return is_array($node) && ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
    }

    /**
     * The kind name of a decoded node for a loss entry: a kind the AST does not name keeps its own spelling.
     */
    public static function name(mixed $node): string
    {
        if ($node instanceof Node) {
            return $node->type()->value;
        }
        $type = is_array($node) ? $node['type'] ?? null : null;

        return $type instanceof NodeType ? $type->value : (is_string($type) ? $type : '');
    }

    /**
     * @param array<string, DecodedValue> $tree
     *
     * @return array<string, DecodedValue>
     */
    public function tree(array $tree): array
    {
        if (!is_string($tree['type'] ?? null)) {
            return $tree;
        }
        $tree['type'] = NodeType::tryFrom($tree['type']) ?? $tree['type'];
        unset($tree['id']);
        foreach ($tree as $key => $item) {
            if (is_array($item) && !isset(self::OPAQUE[$key])) {
                $tree[$key] = $this->value($item);
            }
        }

        return $tree;
    }

    /**
     * `tree()` for a node of any decoded list or map.
     *
     * @param array<DecodedValue> $node
     *
     * @return array<DecodedValue>
     */
    public function decoded(array $node): array
    {
        return is_string($node['type'] ?? null) ? $this->node($node) : $node;
    }

    /**
     * `tree()` in place, for a caller that holds the only copy of a large tree: no node array is copied.
     *
     * @param array<string, DecodedValue> $tree
     */
    public function convert(array &$tree): void
    {
        if (!is_string($tree['type'] ?? null)) {
            return;
        }
        $tree['type'] = NodeType::tryFrom($tree['type']) ?? $tree['type'];
        unset($tree['id']);
        foreach ($tree as $key => &$item) {
            if (is_array($item) && !isset(self::OPAQUE[$key])) {
                $this->convertValue($item);
            }
        }
        unset($item);
    }

    /**
     * @param array<DecodedValue> $value
     */
    private function convertValue(array &$value): void
    {
        $node = isset($value['type']) && is_string($value['type']);
        if ($node) {
            $value['type'] = NodeType::tryFrom($value['type']) ?? $value['type'];
            unset($value['id']);
        }
        foreach ($value as $key => &$item) {
            if (is_array($item) && !($node && isset(self::OPAQUE[$key]))) {
                $this->convertValue($item);
            }
        }
        unset($item);
    }

    /**
     * @param array<DecodedValue> $blocks
     *
     * @return array<DecodedValue>
     */
    public function blocks(array $blocks): array
    {
        foreach ($blocks as $key => $block) {
            if (is_array($block) && is_string($block['type'] ?? null)) {
                $blocks[$key] = $this->node($block);
            }
        }

        return $blocks;
    }

    /**
     * @param array<DecodedValue> $node
     *
     * @return array<DecodedValue>
     */
    private function node(array $node): array
    {
        $type = $node['type'];
        if (is_string($type)) {
            $node['type'] = NodeType::tryFrom($type) ?? $type;
        }
        unset($node['id']);
        foreach ($node as $key => $item) {
            if (is_array($item) && !isset(self::OPAQUE[$key])) {
                $node[$key] = $this->value($item);
            }
        }

        return $node;
    }

    /**
     * @param array<DecodedValue> $value
     *
     * @return array<DecodedValue>
     */
    private function value(array $value): array
    {
        if (isset($value['type']) && is_string($value['type'])) {
            return $this->node($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->value($item);
            }
        }

        return $value;
    }
}
