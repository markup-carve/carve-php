<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The chip shape of `ColorSwatch::bundle()`.
 */
enum SwatchShape: string
{
    case Square = 'square';
    case Round = 'round';
    case Ring = 'ring';
}
