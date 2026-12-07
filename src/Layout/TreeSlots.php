<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Value\JsonValue;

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
        $node = $this->tree;
        foreach (array_slice($segments, 1) as $segment) {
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
}
