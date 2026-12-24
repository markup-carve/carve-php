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
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $ahead What the round asks for behind that child.
     * @param int $reach The child from which on the text behind the window can change what the rounds before asked for.
     */
    public function __construct(
        public readonly int $place,
        public readonly array $asked,
        public readonly array $before,
        public readonly array $ahead,
        public readonly int $reach,
    ) {
    }
}
