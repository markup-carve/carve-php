<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * How a list item or quote continues its lines (C2-L-047).
 */
enum ContinuationStyle: string
{
    case Lazy = 'lazy';
    case Indent = 'indent';
    case MarkerLine = 'marker-line';
    case None = 'none';
}
