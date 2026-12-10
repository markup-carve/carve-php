<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * How `Navigation::headingNumbers()` writes a cross-reference to a numbered heading.
 *
 * @internal
 */
enum CrossReferenceForm: string
{
    case Number = 'number';
    case NumberTitle = 'number-title';
    case Title = 'title';
}
