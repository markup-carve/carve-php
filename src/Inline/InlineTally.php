<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * What the inline passes of one parse call made, over the document and every file it includes.
 *
 * @internal
 */
final class InlineTally
{
    /**
     * Whether an inline pass read an abbreviation (C2-I-098), whose node carries an expansion.
     */
    public bool $abbreviation = false;
}
