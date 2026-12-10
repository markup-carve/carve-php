<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\NodeType;
use function array_slice;
use function is_array;
use function is_string;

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
        $name = $this->field(array_slice($segments, 1), 'name');
        foreach ((array)($this->tree['extensions'] ?? []) as $declaration) {
            if (is_array($declaration) && ($declaration['name'] ?? null) === $name && is_array($declaration['slots'] ?? null)) {
                // A non-string entry matches no segment and keeps the strings in their relative order.
                return array_values(array_filter($declaration['slots'], is_string(...)));
            }
        }

        return [];
    }

    public function nodeType(string $path): ?NodeType
    {
        $type = $this->field($path === '' ? [] : array_slice(explode('/', $path), 1), 'type');

        return $type === null ? null : NodeType::tryFrom($type);
    }

    /**
     * @param array<string> $segments
     * @param string $name
     *
     * @return string|null The string field `$name` of the node the segments name.
     */
    private function field(array $segments, string $name): ?string
    {
        $node = $this->tree;
        foreach ($segments as $segment) {
            $node = is_array($node) ? $node[ctype_digit($segment) ? (int)$segment : SlotOrder::unescape($segment)] ?? null : null;
        }
        $value = is_array($node) ? $node[$name] ?? null : null;

        return is_string($value) ? $value : null;
    }
}
