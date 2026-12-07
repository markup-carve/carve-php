<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\BlockNode;
use MarkupCarve\Carve\Ast\InlineNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\Value\Position;
use WeakMap;

/**
 * Finds RFC 6901 paths through the generated tree's declared structural slots.
 *
 * @internal
 */
final class TypedNodePaths
{
    /**
     * The slot specifications of each kind, split at their dots.
     *
     * @var array<string, list<list<string>>>
     */
    private static array $slotParts = [];

    /**
     * @var int
     */
    private const DESCENTS = 8;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $paths;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    private ?WeakMap $targets = null;

    /**
     * Every target is a block, so the walk passes over inline nodes; a target it misses sends it round once more.
     */
    private bool $blocksOnly = false;

    /**
     * The path of every node, or with `$targets` only of those nodes; that walk stops once each target has a path.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param list<\MarkupCarve\Carve\Ast\Node>|null $targets
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    public function collect(Node $root, ?array $targets = null): WeakMap
    {
        $this->paths = new WeakMap();
        $this->targets = null;
        if ($targets !== null) {
            $unfound = [];
            foreach ($targets as $target) {
                // A descent per target is cheap for a few findings; many targets share one walk instead.
                if (count($targets) > self::DESCENTS || (!isset($this->paths[$target]) && !$this->descend($root, $target))) {
                    $unfound[] = $target;
                }
            }
            if ($unfound === []) {
                return $this->paths;
            }
            $this->targets = new WeakMap();
            foreach ($unfound as $target) {
                $this->targets[$target] = true;
            }
            foreach ($targets as $target) {
                $this->targets[$target] = true;
            }
            $this->blocksOnly = true;
            foreach ($targets as $target) {
                $this->blocksOnly = $this->blocksOnly && $target instanceof BlockNode;
            }
        }
        $this->walk($root);
        if ($this->blocksOnly && count($this->paths) < count($this->targets ?? [])) {
            $this->blocksOnly = false;
            $this->walk($root);
        }

        return $this->paths;
    }

    private function walk(Node $root): void
    {
        $stack = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($this->targets === null) {
                $this->paths[$node] = $path;
            } elseif (isset($this->targets[$node]) && !isset($this->paths[$node])) {
                $this->paths[$node] = $path;
                if (count($this->paths) === count($this->targets)) {
                    break;
                }
            }
            $kind = $node->type()->value;
            foreach (self::$slotParts[$kind] ??= self::split(NodeSlotOrder::BY_KIND[$kind]) as $parts) {
                $this->at($node, $parts, $path, $stack);
            }
        }
    }

    /**
     * The path of a positioned target, found by descending only into nodes whose range holds the target's range.
     *
     * @return bool False when the descent did not reach the target, which a full walk then finds.
     */
    private function descend(Node $root, Node $target): bool
    {
        $range = property_exists($target, 'pos') ? $target->pos : null;
        if (!$range instanceof Position) {
            return false;
        }
        $work = [[$root, '']];
        while ($work !== []) {
            [$node, $path] = array_pop($work);
            $children = [];
            $kind = $node->type()->value;
            foreach (self::$slotParts[$kind] ??= self::split(NodeSlotOrder::BY_KIND[$kind]) as $parts) {
                $this->at($node, $parts, $path, $children);
            }
            foreach ($children as [$child, $childPath]) {
                if ($child === $target) {
                    $this->paths[$target] = $childPath;

                    return true;
                }
                $pos = property_exists($child, 'pos') ? $child->pos : null;
                if ($pos instanceof Position && $pos->startOffset <= $range->startOffset && $range->endOffset <= $pos->endOffset) {
                    $work[] = [$child, $childPath];
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $slots
     *
     * @return list<list<string>>
     */
    private static function split(array $slots): array
    {
        $parts = [];
        foreach ($slots as $slot) {
            $parts[] = explode('.', $slot);
        }

        return $parts;
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<string> $parts
     * @param string $path
     * @param list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $stack
     */
    private function at(object|array $value, array $parts, string $path, array &$stack): void
    {
        if ($parts === []) {
            $this->pushNodes($value, $path, $stack);

            return;
        }
        $part = array_shift($parts);
        if ($part === '*') {
            $members = is_array($value) ? $value : ($value->items ?? []);
            if (is_array($members)) {
                foreach ($members as $key => $member) {
                    if (is_object($member) || is_array($member)) {
                        $this->at($member, $parts, $path . '/' . $this->escape($key), $stack);
                    }
                }
            }

            return;
        }
        $next = is_array($value) ? ($value[$part] ?? null) : ($value->{$part} ?? null);
        if (is_array($next) || is_object($next)) {
            $this->at($next, $parts, $path . '/' . $this->escape($part), $stack);
        }
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param string $path
     * @param list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $stack
     */
    private function pushNodes(object|array $value, string $path, array &$stack): void
    {
        if ($value instanceof Node) {
            $stack[] = [$value, $path];

            return;
        }
        $members = is_array($value) ? $value : get_object_vars($value);
        $members = is_array($members['items'] ?? null) ? $members['items'] : $members;
        foreach ($members as $key => $member) {
            if ($this->blocksOnly && $member instanceof InlineNode) {
                continue;
            }
            if (is_array($member) || is_object($member)) {
                $this->pushNodes($member, $path . '/' . $this->escape($key), $stack);
            }
        }
    }

    private function escape(string|int $part): string
    {
        if (is_int($part)) {
            return (string)$part;
        }

        return str_replace('/', '~1', str_replace('~', '~0', (string)$part));
    }
}
