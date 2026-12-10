<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * How an import kept the construct an assessment is about.
 */
enum Fidelity: string
{
    case Preserved = 'preserved';
    case Normalized = 'normalized';
    case Degraded = 'degraded';
    case Dropped = 'dropped';
}
