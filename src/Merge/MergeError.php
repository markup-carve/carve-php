<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use MarkupCarve\Carve\CarveException;
use UnexpectedValueException;

/**
 * `CarveMergeError`: a merge that cannot produce a result at all (C2-T-063).
 */
final class MergeError extends UnexpectedValueException implements CarveException
{
}
