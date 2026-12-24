<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * A round `InlineWindows` foresees: the first child it asks at, what it asks for there, and the escapes before it.
 *
 * @internal
 */
final class InlineStop
{
    /**
     * @param int $place
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     * @param array<int, list<int>> $before The offsets the texts of the window hold before the round, by text node id.
     */
    public function __construct(public readonly int $place, public readonly array $asked, public readonly array $before)
    {
    }

    /**
     * Whether both rounds ask for the same escapes at their child.
     */
    public function asksLike(self $other): bool
    {
        return self::keys($this->asked) === self::keys($other->asked);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return list<string>
     */
    public static function keys(array $escapes): array
    {
        $keys = array_map(static fn (Escape $escape): string => spl_object_id($escape->node) . '.' . $escape->at, array_values($escapes));
        sort($keys);

        return $keys;
    }
}
