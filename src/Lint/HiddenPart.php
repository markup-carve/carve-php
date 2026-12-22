<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The brackets of a part of a content that is read as text.
 *
 * @internal
 */
final readonly class HiddenPart
{
    /**
     * @param int $before The open brackets before the part.
     * @param int $closed The unmatched `]` in it.
     * @param int $opened The unmatched `[` in it.
     * @param int $next Where to read on.
     */
    public function __construct(
        public int $before,
        private int $closed,
        private int $opened,
        public int $next,
    ) {
    }

    /**
     * The unmatched `]` in the part and behind it.
     */
    public function closers(int $behind): int
    {
        return $this->closed + max(0, $behind - $this->opened);
    }
}
