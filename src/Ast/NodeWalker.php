<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use Generator;
use InvalidArgumentException;
use LogicException;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;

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
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function visit(Node $node): Generator
    {
        yield $node;

        foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $path) {
            if ($path === 'slots.*' && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
                yield from $this->extensionSlotNodes($node);

                continue;
            }

            yield from $this->at($node, explode('.', $path));
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\BlockExtension|\MarkupCarve\Carve\Ast\Generated\InlineExtension $extension
     *
     * @throws \InvalidArgumentException When a slot is absent from the document's extension declaration.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function extensionSlotNodes(BlockExtension|InlineExtension $extension): Generator
    {
        $items = $extension->slots === null ? [] : $extension->slots->items;
        $declared = $this->extensionSlots[$extension->name] ?? null;
        if ($declared !== null) {
            $extra = array_diff(array_keys($items), $declared);
            if ($extra !== []) {
                throw new InvalidArgumentException('Undeclared extension slot ' . $extension->name . '/' . reset($extra));
            }
        }
        $names = $declared ?? array_keys($items);
        foreach ($names as $name) {
            yield from $this->nodes($items[$name] ?? []);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<string> $parts
     *
     * @throws \LogicException When a generated node is missing a declared slot.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function at(object|array $value, array $parts): Generator
    {
        if ($parts === []) {
            yield from $this->nodes($value);

            return;
        }
        $part = array_shift($parts);
        if ($part === '*') {
            foreach ($this->members($value) as $member) {
                yield from $this->at($member, $parts);
            }

            return;
        }
        if (is_object($value) && !property_exists($value, $part)) {
            throw new LogicException(sprintf('Missing AST slot %s on %s', $part, $value::class));
        }
        $next = is_array($value) ? ($value[$part] ?? null) : $value->{$part};
        if (is_object($next) || is_array($next)) {
            yield from $this->at($next, $parts);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(object|array $value): Generator
    {
        if ($value instanceof Node) {
            yield from $this->visit($value);

            return;
        }
        foreach ($this->members($value) as $member) {
            yield from $this->nodes($member);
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
