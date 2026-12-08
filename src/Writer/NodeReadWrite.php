<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;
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
     * @var array<class-string, array{array<int, string>, array<int, string>}> `nodeFields()` and `walkFields()` by
     *   node class, shared by every reader.
     */
    private static array $nodeFields = [];

    /**
     * The fields that hold a node or a list, by name in the order the decoded form keys them: declared fields first,
     * `children` last. Scalars and value objects are left out.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    public function fieldValues(Node|array $node): array
    {
        $out = [];
        if ($node instanceof Node) {
            foreach ($this->nodeFields($node) as $name) {
                $value = $node->{$name};
                if ($value instanceof Node || is_array($value)) {
                    $out[$name] = $value;
                }
            }

            return $out;
        }
        foreach ($node as $name => $value) {
            if (is_string($name) && ($value instanceof Node || is_array($value))) {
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
     * @param \ReflectionClass<\MarkupCarve\Carve\Ast\Node> $class
     *
     * @return array{array<int, string>, array<int, string>}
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

        return [$names, $walked];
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
     * One step of a path: the field `$part` of a node, or the entry `$part` of a list. Null where it holds no node or
     * list.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     * @param string $part
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    public function step(Node|array $value, string $part): Node|array|null
    {
        $next = $value instanceof Node ? (property_exists($value, $part) ? $value->{$part} : null) : $value[$part] ?? null;

        return $next instanceof Node || is_array($next) ? $next : null;
    }

    /**
     * The start and end offset of a node's position: a readonly `Position`, or the read-back form
     * `startOffset << 32 | endOffset` (`TreeEncoder::offsets()`).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array{int, int}|null
     */
    public function offsets(Node|array|null $node): ?array
    {
        if (is_array($node)) {
            $pos = $node['pos'] ?? null;
            if (is_array($pos) && is_int($pos['startOffset'] ?? null) && is_int($pos['endOffset'] ?? null)) {
                return [$pos['startOffset'], $pos['endOffset']];
            }

            return TreeEncoder::offsets($pos);
        }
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
        $fields = $this->fieldValues($node);
        $slots = $this->slots($node);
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
     * The named block lists of an extension's `slots`, empty where it has none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return array<string, array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>>
     */
    public function slots(Node|array $node): array
    {
        if ($node instanceof Node) {
            $slots = property_exists($node, 'slots') ? $node->slots : null;

            return $slots instanceof NodeSlots ? $slots->items : [];
        }
        $out = [];
        foreach (is_array($node['slots'] ?? null) ? $node['slots'] : [] as $name => $blocks) {
            $list = [];
            foreach (is_array($blocks) ? $blocks : [] as $at => $block) {
                if ($block instanceof Node || is_array($block)) {
                    $list[(int)$at] = $block;
                }
            }
            $out[(string)$name] = $list;
        }

        return $out;
    }

    /**
     * A copy of an extension with `$slots`.
     *
     * @phpstan-return (
     *     $node is array<string, DecodedValue>
     *     ? array<string, DecodedValue>
     *     : ($node is array ? array<DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     * )
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<string, array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>> $slots
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public function withSlots(Node|array $node, array $slots): Node|array
    {
        if (is_array($node)) {
            return $this->with($node, ['slots' => $slots]);
        }
        $items = [];
        foreach ($slots as $name => $blocks) {
            $items[$name] = [];
            foreach ($this->readonlyFields(array_values($blocks)) as $block) {
                if ($block instanceof Node) {
                    $items[$name][] = $block;
                }
            }
        }

        return $this->with($node, ['slots' => new NodeSlots($items)]);
    }

    /**
     * `TreeEquality::equal()` of two nodes of the same form; a readonly node is read without its ids (C2-A-228).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $a
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $b
     */
    public function equal(Node|array $a, Node|array $b): bool
    {
        $arrays = new ReadonlyInput(kinds: true, nodeIds: false);

        return TreeEquality::equal(
            $a instanceof Node ? $arrays->subtree($a) : $a,
            $b instanceof Node ? $arrays->subtree($b) : $b,
        );
    }
}
