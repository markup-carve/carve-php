<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * What an open entry is to the text behind it.
 *
 * @internal
 */
enum EntryRole
{
    case Delimiter;
    case Bracket;

    /**
     * A note that is text and still bounds the delimiters behind it.
     */
    case TextNote;
}
