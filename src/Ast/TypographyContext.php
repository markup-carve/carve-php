<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

/**
 * The quote context of one prose slot for the tree typography call (C2-I-104).
 *
 * @internal
 */
final class TypographyContext
{
    /**
     * The code point before the next character, -1 at the start of the slot.
     */
    public int $previous = -1;

    /**
     * The previous character is an opening quote this call or the tree converted.
     */
    public bool $convertedOpener = false;
}
