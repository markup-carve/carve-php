<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Whether an import assessment was read off the input or inferred.
 */
enum Confidence: string
{
    case Exact = 'exact';
    case Inferred = 'inferred';
}
