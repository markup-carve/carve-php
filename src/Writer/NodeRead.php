<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;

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
     * The source position of a readonly node, null where it carries none.
     */
    public function pos(Node $node): ?Position
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos : null;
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
        return $this->stringOf($node instanceof Node ? $node->form ?? null : $node['form'] ?? null);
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
        return $this->stringOf($node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null);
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
     * Whether the node holds a non-null value in one of `$fields`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<string> $fields
     */
    public function hasAny(Node|array $node, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($node instanceof Node ? isset($node->{$field}) : isset($node[$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names of `$fields` the node holds a non-null value in, in the order of `$fields`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string> $fields
     *
     * @return array<string>
     */
    public function setFields(Node $node, array $fields): array
    {
        $set = [];
        foreach ($fields as $field) {
            if (isset($node->{$field})) {
                $set[] = $field;
            }
        }

        return $set;
    }

    /**
     * Whether every field of the node is a scalar or an enum case: no attributes, nodes, lists or value objects.
     */
    public function scalarOnly(Node $node): bool
    {
        // Generated nodes hold public properties only, so the cast keys them by name, without access checks.
        foreach ((array)$node as $field) {
            if (is_array($field) || (is_object($field) && !$field instanceof BackedEnum)) {
                return false;
            }
        }

        return true;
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
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;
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
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;
        if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
            return null;
        }

        /** @var array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node> $value */
        return $value;
    }

    /**
     * The value of `$field`, an enum case as its schema value: the one read of a field by a computed name.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     *
     * @return DecodedValue
     */
    public function field(Node|array|null $node, string $field): mixed
    {
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;

        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * The fields of a node or a value object by name, each enum case as its schema value: the one walk over all fields
     * of a node. A readonly node gives its public properties, with null for the unset ones.
     *
     * @param object|array<DecodedValue> $node
     *
     * @return array<DecodedValue>
     */
    public function fields(object|array $node): array
    {
        // Generated nodes and value objects hold public properties only, so the cast keys them by name.
        $fields = is_array($node) ? $node : (array)$node;
        foreach ($fields as $name => $value) {
            if ($value instanceof BackedEnum) {
                $fields[$name] = $value->value;
            }
        }

        return $fields;
    }

    /**
     * A field value read as a string: a string as it is, an enum case as its schema value, anything else null.
     *
     * @param DecodedValue $value
     */
    public function stringOf(mixed $value): ?string
    {
        return is_string($value) ? $value : ($value instanceof BackedEnum ? (string)$value->value : null);
    }
}
