<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use function count;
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

    private int $next = 0;

    public function put(Attrs $attrs, string $slot, string $key, string $value): void
    {
        if (!isset($this->positions[$slot]) && $this->next < count($attrs->pairs)) {
            $this->indexUntil($attrs, $slot);
        }
        if (isset($this->positions[$slot])) {
            $attrs->pairs[$this->positions[$slot]][1] = $value;

            return;
        }
        $attrs->pairs[] = [$key, $value];
        $this->positions[$slot] = array_key_last($attrs->pairs);
        $this->next++;
    }

    /**
     * A merge may only replace a key near the front of a long list. Stop at that key and
     * resume on the next miss. Supplied pairs with sparse offsets need their actual keys.
     */
    private function indexUntil(Attrs $attrs, string $slot): void
    {
        if (!array_is_list($attrs->pairs)) {
            foreach ($attrs->pairs as $i => [$name]) {
                $this->positions[$this->slot($name)] ??= $i;
            }
            $this->next = count($attrs->pairs);

            return;
        }
        $end = count($attrs->pairs);
        while ($this->next < $end) {
            $i = $this->next++;
            $existing = $this->slot($attrs->pairs[$i][0]);
            $this->positions[$existing] ??= $i;
            if ($existing === $slot) {
                return;
            }
        }
    }

    private function slot(string $name): string
    {
        return in_array($name, self::SEMANTIC_KEYS, true) ? strtoupper($name) : strtolower($name);
    }
}
