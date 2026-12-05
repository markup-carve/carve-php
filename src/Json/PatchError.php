<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\CarveException;
use UnexpectedValueException;

/**
 * A patch that cannot be applied: `path` points into the patch or the resulting tree (C2-T-045).
 */
final class PatchError extends UnexpectedValueException implements CarveException
{
    public function __construct(public readonly string $path, public readonly string $reason)
    {
        parent::__construct(($path === '' ? '/' : $path) . ': ' . $reason);
    }
}
