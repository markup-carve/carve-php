<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;

/**
 * Field reads of `NodeRead` for the writer's plan.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadPlan
{
    /**
     * Fields that never hold a child position, though the decoded form may give them as a list of arrays.
     *
     * @var array<string, true>
     */
    private const NOT_NODE_LISTS = [
        'attrs' => true,
        'metadata' => true,
        'data' => true,
        'pos' => true,
        'segments' => true,
        'props' => true,
    ];

    /**
     * Every list of nodes the node holds, by field name, in the order the decoded form keys them: declared fields
     * first, `children` last.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return array<string, array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>>
     */
    public function nodeLists(Node|array $node): array
    {
        $fields = $node instanceof Node ? (array)$node : $node;
        $lists = [];
        foreach ($fields as $name => $value) {
            if (
                !is_string($name) || isset(self::NOT_NODE_LISTS[$name]) || !is_array($value) || !array_is_list($value)
                || ($value !== [] && !is_array($value[0]) && !$value[0] instanceof Node)
            ) {
                continue;
            }
            $lists[$name] = $this->nodesIn($value);
        }
        if ($node instanceof Node && isset($lists['children'])) {
            $children = $lists['children'];
            unset($lists['children']);
            $lists['children'] = $children;
        }

        return $lists;
    }

    /**
     * The nodes of a list given untyped, keys kept (they are path segments); other entries are left out.
     *
     * @param array<mixed> $values
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    public function nodesIn(array $values): array
    {
        $nodes = [];
        foreach ($values as $at => $value) {
            if (is_int($at) && ($value instanceof Node || is_array($value))) {
                $nodes[$at] = $value;
            }
        }

        return $nodes;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function glyph(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->glyph ?? null : $node['glyph'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The `kind` of a smart punctuation node (`left_double_quote`, `em_dash`, ...), empty for other nodes.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function smartKind(Node|array|null $node): string
    {
        $value = $node instanceof Node ? $node->kind ?? null : $node['kind'] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : '');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function refForm(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->refForm ?? null : $node['refForm'] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : null);
    }

    /**
     * Whether a math node is display math.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function display(Node|array|null $node): bool
    {
        $value = $node instanceof Node ? $node->display ?? null : $node['display'] ?? null;

        return $value === true;
    }

    /**
     * Whether a list item carries a task box. The readonly `task` is a value object, which `has()` does not read.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function hasTask(Node|array|null $node): bool
    {
        if ($node instanceof Node) {
            return $node instanceof ListItem && $node->task !== null;
        }

        return isset($node['task']);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function hasRole(Node|array|null $node): bool
    {
        return $this->has($node, 'role');
    }

    /**
     * Whether the node carries an attribute set (C2-W-047).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function hasAttrs(Node|array|null $node): bool
    {
        return $this->attrsOf($node) !== null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function attrId(Node|array|null $node): ?string
    {
        $attrs = $this->attrsOf($node);
        $id = $attrs instanceof Attributes ? $attrs->id : (is_array($attrs) ? $attrs['id'] ?? null : null);

        return is_string($id) ? $id : null;
    }

    /**
     * The classes in attribute order, keyed by their position in the set.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array<int, string>
     */
    public function attrClasses(Node|array|null $node): array
    {
        $attrs = $this->attrsOf($node);
        $classes = is_object($attrs) ? $attrs->classes : $attrs['classes'] ?? null;

        $kept = [];
        foreach (is_array($classes) ? $classes : [] as $at => $class) {
            if (is_int($at) && is_string($class)) {
                $kept[$at] = $class;
            }
        }

        return $kept;
    }

    /**
     * The key-value pairs in attribute order.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array<int, array{string, string}>
     */
    public function attrKeyValues(Node|array|null $node): array
    {
        $attrs = $this->attrsOf($node);
        $pairs = is_object($attrs) ? $attrs->keyValues : $attrs['keyValues'] ?? null;
        $kept = [];
        foreach (is_array($pairs) ? $pairs : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null)) {
                $kept[] = [$pair[0], $pair[1]];
            }
        }

        return $kept;
    }

    /**
     * The language of a code-like node (`:lang` in its block).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function lang(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->lang ?? null : $node['lang'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes|\MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs|array<DecodedValue>|null
     */
    private function attrsOf(Node|array|null $node): Attributes|SnippetDefinitionAttrs|array|null
    {
        if ($node instanceof Node) {
            $attrs = property_exists($node, 'attrs') ? $node->attrs : null;

            return $attrs instanceof Attributes || $attrs instanceof SnippetDefinitionAttrs ? $attrs : null;
        }
        $attrs = $node['attrs'] ?? null;

        return is_array($attrs) ? $attrs : null;
    }
}
