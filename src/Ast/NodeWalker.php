<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use Generator;

/**
 * Visits a readonly tree in the pinned schema's structural slot order.
 *
 * @internal
 */
final readonly class NodeWalker
{
    public function __construct(private Node $root)
    {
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
            yield from $this->at($node, explode('.', $path));
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<string> $parts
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
        $next = is_array($value) ? ($value[$part] ?? null) : ($value->{$part} ?? null);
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
        foreach (is_array($value) ? $value : get_object_vars($value) as $member) {
            if (is_object($member) || is_array($member)) {
                yield $member;
            }
        }
    }
}
