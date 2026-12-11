<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * Inline scan mode and character checks shared by the plain path and the scanner.
 *
 * @internal
 */
final class InlineSyntax
{
    /**
     * Content of a line block.
     *
     * @var int
     */
    public const LINE_BLOCK = 1;

    /**
     * A hard break after every content line.
     *
     * @var int
     */
    public const HARD_BREAKS = 2;

    /**
     * Content of a caption.
     *
     * @var int
     */
    public const CAPTION = 4;

    /**
     * Content of a table cell.
     *
     * @var int
     */
    public const CELL = 8;

    /**
     * Bytes that need the full inline scanner.
     *
     * @var string
     */
    public const SPECIALS = "\\`!\$<{}%:@#[]^*/\n";
}
