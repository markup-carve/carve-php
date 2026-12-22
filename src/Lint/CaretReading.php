<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * How a bracket scan reads `[^` and `^[` (C2-I-089).
 *
 * @internal
 */
enum CaretReading: int
{
    /**
     * As the parse read them.
     */
    case Parsed = 0;

    /**
     * As ordinary brackets, the way a note reads them.
     */
    case InNote = 1;

    /**
     * Each `[^` with a complete label as a footnote reference.
     */
    case Labels = 2;
}
