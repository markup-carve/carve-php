<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The list element of `Navigation::tableOfContents()`.
 */
enum TocListType: string
{
    case Ul = 'ul';
    case Ol = 'ol';
}
