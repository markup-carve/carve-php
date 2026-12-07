<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\CarveException;
use UnexpectedValueException;

/**
 * `CarveSourcePatchError`: a patch that does not apply to the source, with the RFC 6901 pointer into the patch.
 */
final class SourcePatchError extends UnexpectedValueException implements CarveException
{
    public function __construct(public readonly string $path, public readonly string $reason)
    {
        parent::__construct(($path === '' ? '/' : $path) . ': ' . $reason);
    }
}
