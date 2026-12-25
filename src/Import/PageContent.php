<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Whether an element has content, or is empty (C2-M-124) with or without a page break in it.
 *
 * @internal
 */
enum PageContent
{
    case Filled;
    case Blank;
    case Breaks;
}
