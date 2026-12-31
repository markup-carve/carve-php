<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEquality;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * Field reads of `NodeRead` for the writer's orchestration and repair.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadWrite
{
    /**
     * @var array<class-string, array{array<int, string>, array<int, string>, bool, array<int, string>}> `nodeFields()`,
     *   `walkFields()`, whether the class has `slots`, and the fields `heldLists()` reads, by node class, shared by every
     *   reader.
     */
    private static array $nodeFields = [];

    /**
     * The fields that hold a node or a list, by name in the order the decoded form keys them: declared fields first,
     * `children` last. Scalars and value objects are left out.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> A node, or a list of nodes.
     */
    public function fieldValues(Node $node): array
    {
        $out = [];
        foreach ($this->nodeFields($node) as $name) {
            $value = $node->{$name};
            if ($value instanceof Node || is_array($value)) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /**
     * The properties of a node class whose declared type admits a node or a list, in declaration order with `children`
     * last, as the decoded array form keys them.
     *
     * @return array<int, string>
     */
    private function nodeFields(Node $node): array
    {
        return (self::$nodeFields[$node::class] ??= $this->classifyNodeFields(new ReflectionClass($node)))[0];
    }

    /**
     * The properties of a node class whose declared type admits a node, a list or extension slots, in declaration
     * order: the fields a walk over `(array)$node` reaches a node through.
     *
     * @return array<int, string>
     */
    public function walkFields(Node $node): array
    {
        return (self::$nodeFields[$node::class] ??= $this->classifyNodeFields(new ReflectionClass($node)))[1];
    }

    /**
     * The fields of `walkFields()` the node holds a value in, with that value, in declaration order.
     *
     * @return array<string, DecodedValue>
     */
    public function walkedValues(Node $node): array
    {
        $values = [];
        foreach ((self::$nodeFields[$node::class] ??= $this->classifyNodeFields(new ReflectionClass($node)))[1] as $name) {
            $value = $node->{$name};
            if ($value !== null) {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * The nodes of each field of `walkFields()`, a nested list as its own entry.
     *
     * @return list<non-empty-array<int, \MarkupCarve\Carve\Ast\Node>>
     */
    public function heldLists(Node $node): array
    {
        $fields = (self::$nodeFields[$node::class] ??= $this->classifyNodeFields(new ReflectionClass($node)))[3];
        if ($fields === ['children']) {
            /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
            $children = $node->children ?? [];

            return $children === [] ? [] : [$children];
        }
        $lists = [];
        $pending = [];
        foreach ($fields as $name) {
            $value = $node->{$name};
            if ($value !== null && $value !== []) {
                $pending[] = $value;
            }
        }
        for ($at = 0; array_key_exists($at, $pending); $at++) {
            $value = $pending[$at];
            if ($value instanceof Node) {
                $lists[] = [$value];
            } elseif (is_array($value) && ($value[0] ?? null) instanceof Node) {
                // The generated nodes hold lists of one element type.
                /** @var non-empty-array<int, \MarkupCarve\Carve\Ast\Node> $nodes */
                $nodes = $value;
                $lists[] = $nodes;
            } elseif (is_array($value) || (is_object($value) && !$value instanceof Position)) {
                foreach (is_array($value) ? $value : get_object_vars($value) as $held) {
                    if (is_array($held) || is_object($held)) {
                        $pending[] = $held;
                    }
                }
            }
        }

        return $lists;
    }

    /**
     * @param \ReflectionClass<\MarkupCarve\Carve\Ast\Node> $class
     *
     * @return array{array<int, string>, array<int, string>, bool, array<int, string>}
     */
    private function classifyNodeFields(ReflectionClass $class): array
    {
        $names = [];
        $walked = [];
        $children = false;
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $type = $property->getType();
            if (!$this->holdsNodes($type)) {
                if ($type instanceof ReflectionNamedType && $type->getName() === NodeSlots::class) {
                    $walked[] = $property->getName();
                }

                continue;
            }
            $walked[] = $property->getName();
            if ($property->getName() === 'children') {
                $children = true;
            } else {
                $names[] = $property->getName();
            }
        }
        if ($children) {
            $names[] = 'children';
        }

        // `segments` holds positions only.
        return [$names, $walked, $class->hasProperty('slots'), array_values(array_diff($walked, ['segments']))];
    }

    private function holdsNodes(?ReflectionType $type): bool
    {
        foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if (!$one instanceof ReflectionNamedType) {
                return true;
            }
            $name = $one->getName();
            if (in_array($name, ['array', 'mixed', 'object'], true) || is_a($name, Node::class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One step of a path: the field `$part` of a node, or the entry `$part` of a list of nodes. Null where it holds no
     * node or list.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $value A node or a list.
     * @param string $part
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<mixed>|null
     */
    public function step(Node|array $value, string $part): Node|array|null
    {
        $next = $value instanceof Node ? (property_exists($value, $part) ? $value->{$part} : null) : $value[$part] ?? null;

        return $next instanceof Node || is_array($next) ? $next : null;
    }

    /**
     * The start and end offset of a node's position.
     *
     * @return array{int, int}|null
     */
    public function offsets(?Node $node): ?array
    {
        $pos = $node !== null && property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? [$pos->startOffset, $pos->endOffset] : null;
    }

    /**
     * The fields of a readonly node a tree walk follows, as its decoded form holds them: `fieldValues()` with the
     * extension slots by slot name.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    public function walkedFields(Node $node): array
    {
        $plan = self::$nodeFields[$node::class] ??= $this->classifyNodeFields(new ReflectionClass($node));
        $fields = [];
        foreach ($plan[0] as $name) {
            $value = $node->{$name};
            if ($value instanceof Node || is_array($value)) {
                $fields[$name] = $value;
            }
        }
        $slots = $plan[2] ? $this->slots($node) : [];
        if ($slots === []) {
            return $fields;
        }
        $children = $fields['children'] ?? null;
        unset($fields['children']);
        $fields['slots'] = $slots;
        if ($children !== null) {
            $fields['children'] = $children;
        }

        return $fields;
    }

    /**
     * The walked fields the writer spells: the children of an expanded include are resolution results (C2-N-080).
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    public function writtenFields(Node $node): array
    {
        $fields = $this->walkedFields($node);
        if ($node instanceof IncludeNode) {
            unset($fields['children']);
        }

        return $fields;
    }

    /**
     * The named block lists of an extension's `slots`, empty where it has none.
     *
     * @return array<string, array<int, \MarkupCarve\Carve\Ast\Node>>
     */
    public function slots(Node $node): array
    {
        $slots = property_exists($node, 'slots') ? $node->slots : null;

        return $slots instanceof NodeSlots ? $slots->items : [];
    }

    /**
     * A copy of an extension with `$slots`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, array<int, \MarkupCarve\Carve\Ast\Node>> $slots
     */
    public function withSlots(Node $node, array $slots): Node
    {
        $items = [];
        foreach ($slots as $name => $blocks) {
            $items[$name] = [];
            foreach ($blocks as $block) {
                $items[$name][] = $block;
            }
        }

        return $this->with($node, ['slots' => new NodeSlots($items)]);
    }

    /**
     * `TreeEquality::equal()` of two nodes, each read without its ids (C2-A-228).
     */
    public function equal(Node $a, Node $b): bool
    {
        $arrays = new ReadonlyInput(kinds: true, nodeIds: false);

        return TreeEquality::equal($arrays->subtree($a), $arrays->subtree($b));
    }
}
