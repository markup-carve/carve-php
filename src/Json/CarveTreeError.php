<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\CarveException;
use Throwable;
use UnexpectedValueException;

/**
 * A tree or AST JSON value the reader refuses (C2-A-188, C2-T-006). `path` is an RFC 6901 pointer, empty for the
 * whole value; `reason` is one code of the row in `data/errors.json` (C2-T-080). The detail goes to the message
 * only.
 */
final class CarveTreeError extends UnexpectedValueException implements CarveException
{
    public function __construct(
        public readonly string $path,
        public readonly TreeErrorReason $reason,
        string $detail = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(($detail === '' ? $reason->value : $detail) . ' at ' . ($path === '' ? '/' : $path), 0, $previous);
    }
}
