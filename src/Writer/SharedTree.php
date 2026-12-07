<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Shares equal decoded AST subtrees while the formatter owns the tree. The writer may still vary one copy through
 * PHP's copy-on-write arrays without changing the others.
 *
 * @internal
 */
final class SharedTree
{
    /**
     * @param-out array<string, mixed> $tree
     *
     * @param array<string, mixed> $tree
     */
    public static function deduplicate(array &$tree): void
    {
        $seen = [];
        $deduplicated = $tree;
        self::visit($deduplicated, $seen);
        $root = [];
        foreach ($deduplicated as $name => $value) {
            if (is_string($name)) {
                $root[$name] = $value;
            }
        }
        $tree = $root;
    }

    /**
     * @param array<mixed> $node
     * @param array<string, array<mixed>> $seen
     */
    private static function visit(array &$node, array &$seen): string
    {
        $parts = [];
        foreach (array_keys($node) as $name) {
            $field = &$node[$name];
            if ($field instanceof NodeType) {
                $parts[] = [$name, 'kind', $field->value];
            } elseif (is_array($field) && ($field['type'] ?? null) instanceof NodeType) {
                $parts[] = [$name, 'node', self::visit($field, $seen)];
            } elseif (
                is_array($field) && array_is_list($field) && is_array($field[0] ?? null)
                && ($field[0]['type'] ?? null) instanceof NodeType
            ) {
                $children = [];
                foreach (array_keys($field) as $at) {
                    $child = &$field[$at];
                    $children[] = is_array($child) && ($child['type'] ?? null) instanceof NodeType
                        ? self::visit($child, $seen)
                        : serialize($child);
                    unset($child);
                }
                $parts[] = [$name, 'list', $children];
            } else {
                $parts[] = [$name, 'value', serialize($field)];
            }
            unset($field);
        }
        $key = hash('xxh128', serialize($parts), true);
        if (isset($seen[$key]) && $seen[$key] === $node) {
            $node = $seen[$key];
        } else {
            $seen[$key] = $node;
        }

        return $key;
    }
}
