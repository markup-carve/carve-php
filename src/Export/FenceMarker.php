<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * The character of a code fence that `Carve::safeCodeFence()` builds.
 */
enum FenceMarker: string
{
    case Backtick = '`';
    case Tilde = '~';
}
