<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use function in_array;

/**
 * Positions for one batch of writes to an attribute list. The public pairs can change between batches.
 *
 * @internal
 */
final class AttributeKeyIndex
{
    /**
     * @var list<string>
     */
    public const SEMANTIC_KEYS = ['abbr', 'time', 'kbd'];

    /**
     * @var array<string, int|string>
     */
    private array $positions = [];

    public function put(Attrs $attrs, string $slot, string $key, string $value): void
    {
        if ($this->positions === []) {
            foreach ($attrs->pairs as $i => [$name]) {
                $existing = in_array($name, self::SEMANTIC_KEYS, true) ? strtoupper($name) : strtolower($name);
                $this->positions[$existing] ??= $i;
            }
        }
        if (isset($this->positions[$slot])) {
            $attrs->pairs[$this->positions[$slot]][1] = $value;

            return;
        }
        $attrs->pairs[] = [$key, $value];
        $this->positions[$slot] = array_key_last($attrs->pairs);
    }
}
