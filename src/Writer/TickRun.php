<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * A backtick run in the text of one node of an inline list (CodeAcrossCloser).
 *
 * @internal
 */
final class TickRun
{
    /**
     * @param int $length Its backticks.
     * @param bool $glued It touches a code span, which gives each of its backticks a backslash (C2-W-125, case six).
     * @param int|string $sibling The key of the node of the list it is written in.
     * @param bool $fence It is a fence of a code span, which pairs with its other fence.
     */
    public function __construct(
        public readonly int $length,
        public readonly bool $glued,
        public readonly int|string $sibling,
        public readonly bool $fence = false,
    ) {
    }
}
