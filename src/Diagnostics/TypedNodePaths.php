<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use Closure;
use MarkupCarve\Carve\Ast\BlockNode;
use MarkupCarve\Carve\Ast\InlineNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\Value\Position;
use WeakMap;
use WeakReference;
use function count;
use function is_array;
use function is_int;
use function is_object;

/**
 * Finds RFC 6901 paths through the generated tree's declared structural slots.
 *
 * @internal
 */
final class TypedNodePaths
{
    /**
     * The slot specifications of each kind, grouped by their first part in slot order: that part, its escaped path
     * segment, and the parts below it of every slot under it.
     *
     * @var array<string, list<array{0: string, 1: string, 2: list<list<string>>}>>
     */
    private static array $slotParts = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $paths;

    /**
     * The targets still without a path; null while every node takes one.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    private ?WeakMap $pending = null;

    /**
     * The targets in input order, until the first range check sorts them into `$starts`.
     *
     * @var list<\MarkupCarve\Carve\Ast\Node>
     */
    private array $targets = [];

    /**
     * Target start offsets in ascending order, with the target at the same index in `$byStart`;
     * null when a target has no position or the range check is off.
     *
     * @var list<int>|null
     */
    private ?array $starts = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node>
     */
    private array $byStart = [];

    /**
     * Every target is a block, so the walk passes over inline nodes; a target it misses sends it round once more.
     */
    private bool $blocksOnly = false;

    /**
     * @var \WeakReference<\MarkupCarve\Carve\Ast\Node>|null
     */
    private ?WeakReference $knownRoot = null;

    /**
     * The paths `resolve()` found under `$knownRoot`.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $known;

    /**
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node, string): bool)|null $skips Whether the walk leaves out a slot of a
     *   node, by the slot's first path segment.
     */
    public function __construct(private readonly ?Closure $skips = null)
    {
    }

    /**
     * The paths of `$targets` like `collect()`, remembering those found under the same root: each node has one path,
     * so a later call walks only for targets it has not seen.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param list<\MarkupCarve\Carve\Ast\Node> $targets
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string> Holds the targets found and the nodes of earlier calls.
     */
    public function resolve(Node $root, array $targets): WeakMap
    {
        if ($this->knownRoot?->get() !== $root) {
            $this->knownRoot = WeakReference::create($root);

            return $this->known = $this->find(null, $root, $targets);
        }
        $missing = [];
        foreach ($targets as $target) {
            if (!isset($this->known[$target])) {
                $missing[] = $target;
            }
        }

        return $missing === [] ? $this->known : $this->find($this->known, $root, $missing);
    }

    /**
     * The path of every node, or with `$targets` only of those nodes.
     *
     * Level by level, so the walk stops at the level of the last target. With positioned targets only nodes
     * whose range holds a pending target's start are expanded; the rest follow if a target is still missing.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param list<\MarkupCarve\Carve\Ast\Node>|null $targets
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    public function collect(Node $root, ?array $targets = null): WeakMap
    {
        return $this->find(null, $root, $targets);
    }

    /**
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string>|null $into The paths to add to; null for a new map.
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param list<\MarkupCarve\Carve\Ast\Node>|null $targets
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private function find(?WeakMap $into, Node $root, ?array $targets): WeakMap
    {
        if ($into === null) {
            $this->paths = new WeakMap();
        } else {
            $this->paths = $into;
        }
        $this->pending = null;
        $this->targets = [];
        $this->starts = null;
        $this->byStart = [];
        $this->blocksOnly = false;
        if ($targets !== null) {
            if ($targets === []) {
                return $this->paths;
            }
            $this->pending = new WeakMap();
            $this->blocksOnly = true;
            foreach ($targets as $target) {
                $this->pending[$target] = true;
                $this->blocksOnly = $this->blocksOnly && $target instanceof BlockNode;
            }
            $this->targets = $targets;
        }
        $this->walk($root);
        if ($this->blocksOnly && $this->pending !== null && count($this->pending) > 0) {
            $this->blocksOnly = false;
            $this->targets = [];
            $this->starts = null;
            $this->walk($root);
        }

        return $this->paths;
    }

    private function walk(Node $root): void
    {
        $level = [[$root, '']];
        $passed = [];
        while ($level !== [] && !$this->record($level)) {
            $next = [];
            foreach ($level as $entry) {
                if ($this->mayHold($entry[0])) {
                    $this->expand($entry[0], $entry[1], $next);
                } else {
                    $passed[] = $entry;
                }
            }
            if ($next === []) {
                $this->starts = null;
                $this->targets = [];
                foreach ($passed as $entry) {
                    $this->expand($entry[0], $entry[1], $next);
                }
                $passed = [];
            }
            $level = $next;
        }
    }

    /**
     * Sorts the targets by start offset for the range check, or turns the check off when one has no position.
     */
    private function sortTargets(): void
    {
        $starts = [];
        foreach ($this->targets as $target) {
            $pos = property_exists($target, 'pos') ? $target->pos : null;
            if (!$pos instanceof Position) {
                $this->targets = [];

                return;
            }
            $starts[] = $pos->startOffset;
        }
        $byStart = $this->targets;
        array_multisort($starts, SORT_ASC, SORT_NUMERIC, array_keys($byStart), $byStart);
        $this->starts = $starts;
        $this->byStart = $byStart;
        $this->targets = [];
    }

    /**
     * Gives the nodes of one level their paths.
     *
     * @param list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $level
     *
     * @return bool True once every target has a path.
     */
    private function record(array $level): bool
    {
        if ($this->pending === null) {
            foreach ($level as [$node, $path]) {
                $this->paths[$node] = $path;
            }

            return false;
        }
        foreach ($level as [$node, $path]) {
            if (isset($this->pending[$node])) {
                $this->paths[$node] = $path;
                unset($this->pending[$node]);
            }
        }

        return count($this->pending) === 0;
    }

    /**
     * Whether a node's range holds a pending target's start; unpositioned nodes always may.
     */
    private function mayHold(Node $node): bool
    {
        if ($this->targets !== []) {
            $this->sortTargets();
        }
        $starts = $this->starts;
        $pos = $node->pos ?? null;
        if ($starts === null || !$pos instanceof Position) {
            return true;
        }
        $low = 0;
        $count = count($starts);
        $high = $count;
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($starts[$mid] < $pos->startOffset) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        for ($at = $low; $at < $count && $starts[$at] <= $pos->endOffset; $at++) {
            if (isset($this->pending[$this->byStart[$at]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $next
     */
    private function expand(Node $node, string $path, array &$next): void
    {
        $kind = $node->type()->value;
        foreach (self::$slotParts[$kind] ??= $this->split(NodeSlotOrder::BY_KIND[$kind]) as [$first, $segment, $below]) {
            if ($this->skips !== null && ($this->skips)($node, $first)) {
                continue;
            }
            if ($first === '*') {
                foreach ($below as $rest) {
                    $this->at($node, [$first, ...$rest], 0, $path, $next);
                }

                continue;
            }
            $value = $node->{$first} ?? null;
            if (!is_array($value) && !is_object($value)) {
                continue;
            }
            foreach ($below as $rest) {
                $this->at($value, $rest, 0, $path . $segment, $next);
            }
        }
    }

    /**
     * @param list<string> $slots
     *
     * @return list<array{0: string, 1: string, 2: list<list<string>>}>
     */
    private function split(array $slots): array
    {
        $specs = [];
        $last = null;
        $below = [];
        foreach ($slots as $slot) {
            $parts = explode('.', $slot);
            $first = array_shift($parts);
            if ($last !== null && $last !== $first) {
                $specs[] = [$last, '/' . $this->escape($last), $below];
                $below = [];
            }
            $last = $first;
            $below[] = $parts;
        }
        if ($last !== null) {
            $specs[] = [$last, '/' . $this->escape($last), $below];
        }

        return $specs;
    }

    /**
     * @template TValue
     *
     * @param object|array<array-key, TValue> $value
     * @param list<string> $parts
     * @param int $from The first part still to follow.
     * @param string $path
     * @param list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $stack
     */
    private function at(object|array $value, array $parts, int $from, string $path, array &$stack): void
    {
        $part = $parts[$from] ?? null;
        if ($part === null) {
            $this->pushNodes($value, $path, $stack);

            return;
        }
        if ($part === '*') {
            $members = is_array($value) ? $value : ($value->items ?? []);
            if (is_array($members)) {
                foreach ($members as $key => $member) {
                    if (is_object($member) || is_array($member)) {
                        $this->at($member, $parts, $from + 1, $path . '/' . $this->escape($key), $stack);
                    }
                }
            }

            return;
        }
        $next = is_array($value) ? ($value[$part] ?? null) : ($value->{$part} ?? null);
        if (is_array($next) || is_object($next)) {
            $this->at($next, $parts, $from + 1, $path . '/' . $this->escape($part), $stack);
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
            if ($member instanceof Node) {
                $stack[] = [$member, $path . '/' . (is_int($key) ? $key : $this->escape($key))];
            } elseif (is_array($member) || is_object($member)) {
                $this->pushNodes($member, $path . '/' . $this->escape($key), $stack);
            }
        }
    }

    /**
     * Every place below `$root` where a node `$match` accepts sits, a node kept twice at both, by path in document order.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $match
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public function occurrences(Node $root, Closure $match): array
    {
        $out = [];
        $level = [[$root, '']];
        while ($level !== []) {
            $next = [];
            foreach ($level as [$node, $path]) {
                if ($match($node)) {
                    $out[$path] = $node;
                }
                $this->expand($node, $path, $next);
            }
            $level = $next;
        }
        uksort($out, $this->compare(...));

        return $out;
    }

    /**
     * Document order of two pointers: a node before the nodes inside it, its title first, then its children, then its
     * other slots.
     */
    public function compare(string $left, string $right): int
    {
        $a = explode('/', $left);
        $b = explode('/', $right);
        $count = min(count($a), count($b));
        for ($at = 1; $at < $count; $at++) {
            if ($a[$at] === $b[$at]) {
                continue;
            }
            if (ctype_digit($a[$at]) && ctype_digit($b[$at])) {
                return (int)$a[$at] <=> (int)$b[$at];
            }

            return [$this->slotRank($a[$at]), $a[$at]] <=> [$this->slotRank($b[$at]), $b[$at]];
        }

        return count($a) <=> count($b);
    }

    private function slotRank(string $slot): int
    {
        return match ($slot) {
            'title' => 0,
            'children' => 1,
            default => 2,
        };
    }

    private function escape(string|int $part): string
    {
        return is_int($part) ? (string)$part : str_replace(['~', '/'], ['~0', '~1'], $part);
    }
}
