<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The writer's one read layer over a node: the decoded array the writer walks today, or the readonly node it walks
 * once the writer input flips (stage W2f). Both forms give the same value for each read, so the flip changes only the
 * producer.
 *
 * @phpstan-type WriterNode array<mixed>
 *
 * @internal
 */
final class NodeRead
{
    use NodeReadBlocks;
    use NodeReadInline;
    use NodeReadPlan;
    use NodeReadTables;
    use NodeReadWrite;

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     */
    public static function kind(Node|array|null $node): ?NodeType
    {
        if ($node instanceof Node) {
            return $node->type();
        }
        $type = $node['type'] ?? null;

        return $type instanceof NodeType ? $type : null;
    }

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     */
    public static function is(Node|array|null $node, NodeType $kind): bool
    {
        return self::kind($node) === $kind;
    }

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param array<\MarkupCarve\Carve\Ast\NodeType> $kinds
     */
    public static function isAny(Node|array|null $node, array $kinds): bool
    {
        return in_array(self::kind($node), $kinds, true);
    }

    /**
     * The children, null where the node has none to hold.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     *
     * @return array<int, WriterNode|\MarkupCarve\Carve\Ast\Node>|null
     */
    public static function children(Node|array|null $node): ?array
    {
        $children = self::raw($node, 'children');
        if (!is_array($children)) {
            return null;
        }

        /** @var array<int, WriterNode|\MarkupCarve\Carve\Ast\Node> $children */
        return $children;
    }

    /**
     * The children, an empty list where the node has none.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     *
     * @return array<int, WriterNode|\MarkupCarve\Carve\Ast\Node>
     */
    public static function childList(Node|array|null $node): array
    {
        return self::children($node) ?? [];
    }

    /**
     * The `value` of a text-like node, empty where it has none.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     */
    public static function value(Node|array|null $node): string
    {
        return self::string($node, 'value') ?? '';
    }

    /**
     * The `name` of a node (a snippet, an extension, a symbol).
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     */
    public static function name(Node|array|null $node): ?string
    {
        return self::string($node, 'name');
    }

    /**
     * The authored `form` of a node.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     */
    public static function form(Node|array|null $node): ?string
    {
        return self::string($node, 'form');
    }

    /**
     * The `source` of a node where it is a string.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     */
    public static function source(Node|array|null $node): ?string
    {
        return self::string($node, 'source');
    }

    /**
     * The `alt` text of a node.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     */
    public static function alt(Node|array|null $node): ?string
    {
        return self::string($node, 'alt');
    }

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     */
    public static function string(Node|array|null $node, string $field): ?string
    {
        $value = self::raw($node, $field);

        return is_string($value) ? $value : null;
    }

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     */
    public static function int(Node|array|null $node, string $field): ?int
    {
        $value = self::raw($node, $field);

        return is_int($value) ? $value : null;
    }

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     */
    public static function bool(Node|array|null $node, string $field): ?bool
    {
        $value = self::raw($node, $field);

        return is_bool($value) ? $value : null;
    }

    /**
     * Whether the node holds a non-null `$field`.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     */
    public static function has(Node|array|null $node, string $field): bool
    {
        return self::raw($node, $field) !== null;
    }

    /**
     * A node held in `$field` (a caption, a term), null where there is none.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     *
     * @return WriterNode|\MarkupCarve\Carve\Ast\Node|null
     */
    public static function node(Node|array|null $node, string $field): Node|array|null
    {
        $value = self::raw($node, $field);
        if ($value instanceof Node || (is_array($value) && ($value['type'] ?? null) instanceof NodeType)) {
            /** @var WriterNode|\MarkupCarve\Carve\Ast\Node $value */
            return $value;
        }

        return null;
    }

    /**
     * A list of nodes held in `$field` (a title, a body), null where there is none.
     *
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     *
     * @return array<int, WriterNode|\MarkupCarve\Carve\Ast\Node>|null
     */
    public static function nodes(Node|array|null $node, string $field): ?array
    {
        $value = self::raw($node, $field);
        if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
            return null;
        }

        /** @var array<int, WriterNode|\MarkupCarve\Carve\Ast\Node> $value */
        return $value;
    }

    /**
     * @param WriterNode|\MarkupCarve\Carve\Ast\Node|null $node
     * @param string $field
     */
    private static function raw(Node|array|null $node, string $field): mixed
    {
        if ($node instanceof Node) {
            return property_exists($node, $field) ? $node->{$field} : null;
        }

        return $node[$field] ?? null;
    }
}
