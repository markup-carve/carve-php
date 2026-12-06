<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use MarkupCarve\Carve\CarveException;
use UnexpectedValueException;

/**
 * A malformed, stale or failed reversible tree patch (C2-T-072); `path` is a JSON pointer into the patch, or into the
 * replayed tree under `/result`.
 */
final class CarveReversiblePatchError extends UnexpectedValueException implements CarveException
{
    public function __construct(public readonly string $path, public readonly ReversiblePatchReason $reason)
    {
        parent::__construct(($path === '' ? '/' : $path) . ': ' . $reason->value);
    }
}
