<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * Why an include region selects nothing (C2-N-041); the value is the reason of `include-region-invalid`.
 */
enum RegionError: string
{
    case Malformed = 'has a malformed or unmatched marker in the file';
    case Missing = 'is not opened in the file';
}
