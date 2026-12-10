<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * Where `Navigation::tableOfContents()` inserts the table of contents in the render view.
 */
enum TocPosition: string
{
    case Top = 'top';
    case Bottom = 'bottom';
}
