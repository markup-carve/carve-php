<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The writer's one read layer over a node: the decoded array the writer walks today, or the readonly node it walks
 * once the writer input flips (stage W2f). Both forms give the same value for each read, so the flip changes only the
 * producer. Stateless: `State::$read` holds the one a write uses. What the producer decides per walk (an
 * abbreviation `expansion` dropped past the expansion budget, a render view's `origin`) stays with the producer.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class NodeRead
{
    use NodeReadBlocks;
    use NodeReadEdit;
    use NodeReadInline;
    use NodeReadPlan;
    use NodeReadTables;
    use NodeReadWrite;

    /**
     * The kind of each node class read so far.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, \MarkupCarve\Carve\Ast\NodeType>
     */
    private array $kinds = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function kind(Node|array|null $node): ?NodeType
    {
        if ($node instanceof Node) {
            return $this->kinds[$node::class] ??= $node->type();
        }
        $type = $node['type'] ?? null;

        return $type instanceof NodeType ? $type : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     */
    public function is(Node|array|null $node, NodeType $kind): bool
    {
        if ($node instanceof Node) {
            return ($this->kinds[$node::class] ??= $node->type()) === $kind;
        }

        return ($node['type'] ?? null) === $kind;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param array<\MarkupCarve\Carve\Ast\NodeType> $kinds
     */
    public function isAny(Node|array|null $node, array $kinds): bool
    {
        $kind = $node instanceof Node ? $this->kinds[$node::class] ??= $node->type() : $node['type'] ?? null;

        return $kind instanceof NodeType && in_array($kind, $kinds, true);
    }

    /**
     * The children, null where the node has none to hold.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node>|null
     */
    public function children(Node|array|null $node): ?array
    {
        $children = $node instanceof Node ? $node->children ?? null : $node['children'] ?? null;
        if (!is_array($children)) {
            return null;
        }

        /** @var array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node> $children */
        return $children;
    }

    /**
     * The children, an empty list where the node has none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node>
     */
    public function childList(Node|array|null $node): array
    {
        $children = $node instanceof Node ? $node->children ?? null : $node['children'] ?? null;

        /** @var array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node> */
        return is_array($children) ? $children : [];
    }

    /**
     * The `value` of a text-like node, empty where it has none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function value(Node|array|null $node): string
    {
        $value = $node instanceof Node ? $node->value ?? null : $node['value'] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * The `name` of a node (a snippet, an extension, a symbol).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function name(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->name ?? null : $node['name'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The authored `form` of a node.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function form(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->form ?? null : $node['form'] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : null);
    }

    /**
     * The `source` of a node where it is a string.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function source(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->source ?? null : $node['source'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The `alt` text of a node.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function alt(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->alt ?? null : $node['alt'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     */
    public function string(Node|array|null $node, string $field): ?string
    {
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : null);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     */
    public function int(Node|array|null $node, string $field): ?int
    {
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     */
    public function bool(Node|array|null $node, string $field): ?bool
    {
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * Whether the node holds a non-null `$field`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     */
    public function has(Node|array|null $node, string $field): bool
    {
        if ($node instanceof Node) {
            return isset($node->{$field});
        }

        return isset($node[$field]);
    }

    /**
     * A node held in `$field` (a caption, a term), null where there is none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    public function node(Node|array|null $node, string $field): Node|array|null
    {
        $value = $this->raw($node, $field);
        if ($value instanceof Node || (is_array($value) && ($value['type'] ?? null) instanceof NodeType)) {
            /** @var \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value */
            return $value;
        }

        return null;
    }

    /**
     * A list of nodes held in `$field` (a title, a body), null where there is none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     *
     * @return array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node>|null
     */
    public function nodes(Node|array|null $node, string $field): ?array
    {
        $value = $this->raw($node, $field);
        if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
            return null;
        }

        /** @var array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node> $value */
        return $value;
    }

    /**
     * The field as one of the shapes the reads above take; any other value (a value object of a readonly node, a
     * decoded record) reads as null.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|string|int|bool|null
     */
    private function raw(Node|array|null $node, string $field): Node|array|string|int|bool|null
    {
        $value = $node instanceof Node ? ($node->{$field} ?? null) : ($node[$field] ?? null);
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        return $value instanceof Node || is_array($value) || is_string($value) || is_int($value) || is_bool($value)
            ? $value : null;
    }
}
