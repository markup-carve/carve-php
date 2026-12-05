<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Rendering of a soft line break.
 *
 */
enum SoftBreak: string
{
    case Newline = 'newline';
    case Space = 'space';
    case Br = 'br';
}
