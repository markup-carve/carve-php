<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use Generator;
use LogicException;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use function is_array;
use function is_object;

/**
 * Visits a readonly tree in the pinned schema's structural slot order.
 */
final readonly class NodeWalker
{
    /**
     * Declared structural slot order for each extension name.
     *
     * @var array<string, list<string>>
     */
    private array $extensionSlots;

    public function __construct(private Node $root)
    {
        $slots = [];
        if ($root instanceof Document) {
            foreach ($root->extensions ?? [] as $extension) {
                $slots[$extension->name] = $extension->slots;
            }
        }
        $this->extensionSlots = $slots;
    }

    /**
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    public function walk(): Generator
    {
        yield from $this->visit($this->root);
    }

    /**
     * The nodes `walk()` yields, collected eagerly: one call per node instead of a generator frame per depth level.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    public function all(): array
    {
        $nodes = [];
        $this->collect($this->root, $nodes);

        return $nodes;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType|class-string<\MarkupCarve\Carve\Ast\Node> $filter
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    public function filter(NodeType|string $filter): Generator
    {
        foreach ($this->walk() as $node) {
            if ($filter instanceof NodeType ? $node->type() === $filter : $node instanceof $filter) {
                yield $node;
            }
        }
    }

    /**
     * The direct child nodes of a node, in slot order.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function children(Node $node): array
    {
        return array_merge(...array_values($this->slots($node)));
    }

    /**
     * The direct child nodes of a node by the path of their slot, in slot order.
     *
     * @return array<string, list<\MarkupCarve\Carve\Ast\Node>>
     */
    public function slots(Node $node): array
    {
        $slots = [];
        $metadata = isset($node->metadata);
        foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $path) {
            if (!$metadata && str_starts_with($path, 'metadata.')) {
                continue;
            }
            $nodes = [];
            if ($path === 'slots.*' && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
                foreach ($this->extensionSlotNodes($node, false) as $inside) {
                    $nodes[] = $inside;
                }
            } else {
                $this->collectAt($node, explode('.', $path), $nodes, false);
            }
            $slots[$path] = $nodes;
        }

        return $slots;
    }

    /**
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function visit(Node $node): Generator
    {
        yield $node;
        yield from $this->slotNodes($node, true);
    }

    /**
     * `visit()` without generators, in the same order and with the same errors.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function collect(Node $node, array &$nodes): void
    {
        $nodes[] = $node;
        foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $path) {
            if ($path === 'slots.*' && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
                foreach ($this->extensionSlotNodes($node, true) as $inside) {
                    $nodes[] = $inside;
                }

                continue;
            }
            $this->collectAt($node, explode('.', $path), $nodes);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<string> $parts
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $deep Collect each node's own subtree as well.
     *
     * @throws \LogicException When a generated node is missing a declared slot.
     */
    private function collectAt(object|array $value, array $parts, array &$nodes, bool $deep = true): void
    {
        if ($parts === []) {
            $this->collectNodes($value, $nodes, $deep);

            return;
        }
        $part = array_shift($parts);
        if ($part === '*') {
            foreach ($this->members($value) as $member) {
                $this->collectAt($member, $parts, $nodes, $deep);
            }

            return;
        }
        if (is_object($value) && !property_exists($value, $part)) {
            throw new LogicException(sprintf('Missing AST slot %s on %s', $part, $value::class));
        }
        $next = is_array($value) ? ($value[$part] ?? null) : $value->{$part};
        if (is_object($next) || is_array($next)) {
            $this->collectAt($next, $parts, $nodes, $deep);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $deep
     */
    private function collectNodes(object|array $value, array &$nodes, bool $deep = true): void
    {
        if ($value instanceof Node) {
            if ($deep) {
                $this->collect($value, $nodes);
            } else {
                $nodes[] = $value;
            }

            return;
        }
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $member) {
                if (is_object($member) || is_array($member)) {
                    $this->collectNodes($member, $nodes, $deep);
                }
            }

            return;
        }
        foreach ($this->members($value) as $member) {
            $this->collectNodes($member, $nodes, $deep);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $deep Visit each child's own subtree as well.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function slotNodes(Node $node, bool $deep): Generator
    {
        foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $path) {
            if ($path === 'slots.*' && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
                yield from $this->extensionSlotNodes($node, $deep);

                continue;
            }

            yield from $this->at($node, explode('.', $path), $deep);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension $extension
     * @param bool $deep
     *
     * @throws \MarkupCarve\Carve\Ast\CarveNodeError When a slot is absent from the document's extension declaration.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function extensionSlotNodes(BlockExtension|InlineExtension $extension, bool $deep): Generator
    {
        $items = $extension->slots === null ? [] : $extension->slots->items;
        $declared = $this->extensionSlots[$extension->name] ?? null;
        if ($declared !== null) {
            $extra = array_diff(array_keys($items), $declared);
            if ($extra !== []) {
                throw new CarveNodeError($extension::class, 'slots', 'Undeclared extension slot ' . $extension->name . '/' . reset($extra));
            }
        }
        $names = $declared ?? array_keys($items);
        foreach ($names as $name) {
            yield from $this->nodes($items[$name] ?? [], $deep);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<string> $parts
     * @param bool $deep
     *
     * @throws \LogicException When a generated node is missing a declared slot.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function at(object|array $value, array $parts, bool $deep): Generator
    {
        if ($parts === []) {
            yield from $this->nodes($value, $deep);

            return;
        }
        $part = array_shift($parts);
        if ($part === '*') {
            foreach ($this->members($value) as $member) {
                yield from $this->at($member, $parts, $deep);
            }

            return;
        }
        if (is_object($value) && !property_exists($value, $part)) {
            throw new LogicException(sprintf('Missing AST slot %s on %s', $part, $value::class));
        }
        $next = is_array($value) ? ($value[$part] ?? null) : $value->{$part};
        if (is_object($next) || is_array($next)) {
            yield from $this->at($next, $parts, $deep);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param bool $deep
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(object|array $value, bool $deep): Generator
    {
        if ($value instanceof Node) {
            if ($deep) {
                yield from $this->visit($value);
            } else {
                yield $value;
            }

            return;
        }
        foreach ($this->members($value) as $member) {
            yield from $this->nodes($member, $deep);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     *
     * @return \Generator<int, object|array<array-key, TValue>>
     */
    private function members(object|array $value): Generator
    {
        if (is_object($value) && property_exists($value, 'items')) {
            $items = $value->items;
            $value = is_array($items) ? $items : [];
        }
        if (is_array($value) && !array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach (is_array($value) ? $value : get_object_vars($value) as $member) {
            if (is_object($member) || is_array($member)) {
                yield $member;
            }
        }
    }
}
