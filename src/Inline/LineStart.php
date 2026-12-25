<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * A line start outside every note that may close.
 *
 * @internal
 */
final class LineStart
{
    /**
     * @param int $at
     * @param int $brackets The open brackets.
     * @param int $room How many more entries could be open.
     * @param \MarkupCarve\Carve\Inline\OpenStack $stack
     */
    public function __construct(
        public readonly int $at,
        public readonly int $brackets,
        public readonly int $room,
        public readonly OpenStack $stack,
    ) {
    }
}
