<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use WeakMap;

/**
 * Finds RFC 6901 paths through the generated tree's declared structural slots.
 *
 * @internal
 */
final class TypedNodePaths
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $paths;

    /**
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    public function collect(Node $root): WeakMap
    {
        $this->paths = new WeakMap();
        $stack = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            $this->paths[$node] = $path;
            foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $slot) {
                $this->at($node, explode('.', $slot), $path, $stack);
            }
        }

        return $this->paths;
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
            $members = is_array($value) ? $value : (get_object_vars($value)['items'] ?? []);
            if (is_array($members)) {
                foreach ($members as $key => $member) {
                    if (is_object($member) || is_array($member)) {
                        $this->at($member, $parts, $path . '/' . $this->escape($key), $stack);
                    }
                }
            }

            return;
        }
        $next = is_array($value) ? ($value[$part] ?? null) : (get_object_vars($value)[$part] ?? null);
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
            if (is_array($member) || is_object($member)) {
                $this->pushNodes($member, $path . '/' . $this->escape($key), $stack);
            }
        }
    }

    private function escape(string|int $part): string
    {
        return str_replace('/', '~1', str_replace('~', '~0', (string)$part));
    }
}
