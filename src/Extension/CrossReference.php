<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * How `Navigation::headingNumbers()` writes a cross-reference to a numbered heading.
 */
enum CrossReference: string
{
    case Number = 'number';
    case NumberTitle = 'number-title';
    case Title = 'title';
}
