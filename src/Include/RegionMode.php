<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * How an include directive selects a region (C2-N-037 to C2-N-041): as Carve content or as code.
 */
enum RegionMode: string
{
    case Carve = 'carve';
    case Code = 'code';
}
