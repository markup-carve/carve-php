<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * Where `ColorSwatch::bundle()` writes the chip: before or after the color value, or alone with the value as its
 * title.
 */
enum SwatchPosition: string
{
    case Before = 'before';
    case After = 'after';
    case None = 'none';
}
