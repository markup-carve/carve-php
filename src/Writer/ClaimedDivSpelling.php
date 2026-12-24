<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * How the content of a claimed div is spelled when it is written alone, for its source record (C2-X-026) and for the
 * check that reads the record back.
 *
 * @internal
 */
final readonly class ClaimedDivSpelling
{
    /**
     * @var string
     */
    private const HARD_BREAKS = 'hardbreaks';

    /**
     * C2-W-081: the classes the div keeps. Without a title and a label a hard-break block has its own opener, and its line
     * ends need no backslash.
     *
     * @param array<string> $classes
     * @param bool $described Whether the div has a title or a label.
     *
     * @return list<string>
     */
    public function classes(array $classes, bool $described): array
    {
        return !$described && end($classes) === self::HARD_BREAKS ? [self::HARD_BREAKS] : [];
    }
}
