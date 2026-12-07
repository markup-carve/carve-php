<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * `DeclaredSlots` of a tree decoded to arrays, for the engine call.
 *
 * @internal
 */
final readonly class ArraySlots implements DeclaredSlots
{
    /**
     * @param array<mixed> $tree
     */
    public function __construct(private array $tree)
    {
    }

    /**
     * @param array<string> $segments
     *
     * @return array<int, string>
     */
    public function of(array $segments): array
    {
        $node = $this->tree;
        foreach (array_slice($segments, 1) as $segment) {
            $node = is_array($node) ? $node[ctype_digit($segment) ? (int)$segment : SlotOrder::unescape($segment)] ?? null : null;
        }
        $name = is_array($node) ? $node['name'] ?? null : null;
        foreach ((array)($this->tree['extensions'] ?? []) as $declaration) {
            if (is_array($declaration) && ($declaration['name'] ?? null) === $name && is_array($declaration['slots'] ?? null)) {
                // A non-string entry matches no segment and keeps the strings in their relative order.
                return array_values(array_filter($declaration['slots'], is_string(...)));
            }
        }

        return [];
    }
}
