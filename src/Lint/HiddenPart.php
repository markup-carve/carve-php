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
     * @param \MarkupCarve\Carve\Lint\OpenBrackets $brackets The brackets at the end of the part.
     * @param int $before The open brackets before the part.
     * @param int $closed The unmatched `]` in it.
     * @param int $opened The unmatched `[` in it.
     * @param int $next Where to read on.
     * @param bool $bars Whether no extension may start there.
     */
    public function __construct(
        public OpenBrackets $brackets,
        public int $before,
        public int $closed,
        public int $opened,
        public int $next,
        public bool $bars,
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
