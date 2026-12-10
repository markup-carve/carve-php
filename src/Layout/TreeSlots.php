<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use function array_slice;
use function is_array;
use function is_object;

/**
 * `DeclaredSlots` of a readonly tree. A pointer walks fields by their JSON names; a value object whose one field is
 * `items` stands for its map, as in the tree's JSON.
 *
 * @internal
 */
final readonly class TreeSlots implements DeclaredSlots
{
    /**
     * @var string
     */
    private const ITEMS = 'items';

    /**
     * @var string
     */
    private const NAME = 'name';

    public function __construct(private Document $tree)
    {
    }

    /**
     * @param array<string> $segments
     *
     * @return array<int, string>
     */
    public function of(array $segments): array
    {
        $node = $this->walk(array_slice($segments, 1));
        if (is_object($node)) {
            $node = get_object_vars($node);
        }
        $name = is_array($node) ? $node[self::NAME] ?? null : null;
        foreach ($this->tree->extensions ?? [] as $declaration) {
            if ($declaration->name === $name) {
                return $declaration->slots;
            }
        }

        return [];
    }

    public function nodeType(string $path): ?NodeType
    {
        $node = $path === '' ? $this->tree : $this->walk(array_slice(explode('/', $path), 1));

        return $node instanceof Node ? $node->type() : null;
    }

    /**
     * @param array<string> $segments
     *
     * @return object|array<mixed>|null The node, value object or list the segments name;
     *   null for anything else.
     */
    private function walk(array $segments): object|array|null
    {
        $node = $this->tree;
        foreach ($segments as $segment) {
            $key = ctype_digit($segment) ? (int)$segment : SlotOrder::unescape($segment);
            if ($node instanceof JsonValue) {
                $node = json_decode($node->json, true, 4096, JSON_THROW_ON_ERROR);
            }
            if (is_object($node)) {
                $fields = get_object_vars($node);
                $node = array_keys($fields) === [self::ITEMS] && is_array($fields[self::ITEMS]) ? $fields[self::ITEMS] : $fields;
            }
            $node = is_array($node) ? $node[$key] ?? null : null;
        }

        return is_object($node) || is_array($node) ? $node : null;
    }
}
