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
     * @var list<string> Another class keeps the name on the opener (C2-W-081), so the line ends take a backslash.
     */
    private const CLASS_FORM = [self::HARD_BREAKS, 'k'];

    /**
     * C2-W-081: the classes the div keeps. Without a title and a label a hard-break block has its own opener, and its line
     * ends need no backslash. In both forms a line comment before a break ends its line (`Blocks::$hardLines`).
     *
     * @param array<string> $classes
     * @param bool $described Whether the div has a title or a label.
     *
     * @return list<string>
     */
    public function classes(array $classes, bool $described): array
    {
        if (!in_array(self::HARD_BREAKS, $classes, true)) {
            return [];
        }

        return !$described && end($classes) === self::HARD_BREAKS ? [self::HARD_BREAKS] : self::CLASS_FORM;
    }
}
