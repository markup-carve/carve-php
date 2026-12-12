<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\ListItem;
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
     * @return array<string, array<int, \MarkupCarve\Carve\Ast\Node>>
     */
    public function nodeLists(Node $node): array
    {
        $lists = [];
        foreach (get_object_vars($node) as $name => $value) {
            if (
                !is_string($name) || isset(self::NOT_NODE_LISTS[$name]) || !is_array($value) || !array_is_list($value)
                || ($value !== [] && !is_array($value[0]) && !$value[0] instanceof Node)
            ) {
                continue;
            }
            $lists[$name] = $this->nodesIn($value);
        }
        if (isset($lists['children'])) {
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
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public function nodesIn(array $values): array
    {
        $nodes = [];
        foreach ($values as $at => $value) {
            if (is_int($at) && $value instanceof Node) {
                $nodes[$at] = $value;
            }
        }

        return $nodes;
    }

    public function glyph(?Node $node): ?string
    {
        $value = $node->glyph ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The `kind` of a smart punctuation node (`left_double_quote`, `em_dash`, ...), empty for other nodes.
     */
    public function smartKind(?Node $node): string
    {
        return $this->stringOf($node->kind ?? null) ?? '';
    }

    public function refForm(?Node $node): ?string
    {
        return $this->stringOf($node->refForm ?? null);
    }

    /**
     * Whether a math node is display math.
     */
    public function display(?Node $node): bool
    {
        $value = $node->display ?? null;

        return $value === true;
    }

    /**
     * Whether a list item carries a task box. The readonly `task` is a value object, which `has()` does not read.
     */
    public function hasTask(?Node $node): bool
    {
        return $node instanceof ListItem && $node->task !== null;
    }

    public function hasRole(?Node $node): bool
    {
        return $this->has($node, 'role');
    }

    /**
     * Whether the node carries an attribute set (C2-W-047).
     */
    public function hasAttrs(?Node $node): bool
    {
        return $this->attrsOf($node) !== null;
    }

    public function attrId(?Node $node): ?string
    {
        $attrs = $this->attrsOf($node);

        return $attrs instanceof Attributes ? $attrs->id : null;
    }

    /**
     * The classes in attribute order, keyed by their position in the set.
     *
     * @return array<int, string>
     */
    public function attrClasses(?Node $node): array
    {
        $attrs = $this->attrsOf($node);
        $classes = $attrs?->classes;

        $kept = [];
        foreach ($classes ?? [] as $at => $class) {
            $kept[$at] = $class;
        }

        return $kept;
    }

    /**
     * The key-value pairs in attribute order.
     *
     * @return array<int, array{string, string}>
     */
    public function attrKeyValues(?Node $node): array
    {
        $attrs = $this->attrsOf($node);
        $pairs = $attrs?->keyValues;
        $kept = [];
        foreach ($pairs ?? [] as [$key, $value]) {
            $kept[] = [$key, $value];
        }

        return $kept;
    }

    /**
     * The language of a code-like node (`:lang` in its block).
     */
    public function lang(?Node $node): ?string
    {
        $value = $node->lang ?? null;

        return is_string($value) ? $value : null;
    }

    private function attrsOf(?Node $node): Attributes|SnippetDefinitionAttrs|null
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes || $attrs instanceof SnippetDefinitionAttrs ? $attrs : null;
    }
}
