<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\CarveException;
use Throwable;
use UnexpectedValueException;

/**
 * A JSON Patch that `applyPatch` refuses, applying nothing (C2-T-045). `path` is an RFC 6901 pointer, empty for the
 * whole value; `reason` is one code of the row in `data/errors.json` (C2-T-080). The detail goes to the message
 * only.
 */
final class CarvePatchError extends UnexpectedValueException implements CarveException
{
    public function __construct(
        public readonly string $path,
        public readonly PatchErrorReason $reason,
        string $detail = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(($path === '' ? '/' : $path) . ': ' . ($detail === '' ? $reason->value : $detail), 0, $previous);
    }
}
