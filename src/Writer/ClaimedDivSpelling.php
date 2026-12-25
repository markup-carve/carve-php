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
     * @var list<string> A second class stands for the name, so the div has the class form and its line ends take a backslash.
     */
    private const CLASS_FORM = [self::HARD_BREAKS, 'k'];

    /**
     * C2-W-081: the classes the div keeps. A claimed div has a name, so it has the class form, except where the class
     * itself is the name and no title or label needs that form. In both forms a line comment before a break ends its
     * line (`Blocks::$hardLines`).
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

        return !$described && count($classes) === 1 ? [self::HARD_BREAKS] : self::CLASS_FORM;
    }
}
