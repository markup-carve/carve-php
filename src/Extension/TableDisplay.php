<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * How `TableChart` writes the table below its chart: open, or in a collapsed `<details>`.
 */
enum TableDisplay: string
{
    case Visible = 'visible';
    case Details = 'details';
}
