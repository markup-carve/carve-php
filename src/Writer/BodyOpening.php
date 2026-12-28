<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\BlockContent;

/**
 * What opens a body with content.
 *
 * @internal
 */
final readonly class BodyOpening
{
    /**
     * @param non-empty-list<int> $counts How many bare blocks stand before the first content of the body, and before that of
     *   each section or extension that gives it.
     * @param \MarkupCarve\Carve\Ast\BlockContent $first The first content.
     * @param bool $startsWithBreak Whether a line break opens it.
     */
    public function __construct(public array $counts, public BlockContent $first, private bool $startsWithBreak)
    {
    }

    /**
     * Whether something stands before the first content that is not written.
     */
    public function isBlank(): bool
    {
        return $this->startsWithBreak || array_sum($this->counts) > 0;
    }
}
