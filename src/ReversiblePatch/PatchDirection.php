<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * The replay direction of a reversible tree patch (C2-T-071).
 */
enum PatchDirection: string
{
    case Forward = 'forward';
    case Inverse = 'inverse';
}
