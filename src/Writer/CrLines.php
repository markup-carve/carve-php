<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Which lines of one CR stay in a body, where the line ending takes the CR (C2-W-016).
 *
 * @internal
 */
enum CrLines
{
    case Blank;

    case StayInHeading;

    /**
     * Below an attribute line and in a heading.
     */
    case StayUnderAttributes;

    public function staysInHeading(): bool
    {
        return $this !== self::Blank;
    }

    public function staysUnderAttributes(): bool
    {
        return $this === self::StayUnderAttributes;
    }
}
