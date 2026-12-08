<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\CarveException;
use Throwable;
use UnexpectedValueException;

/**
 * A source-layout sidecar the reader refuses (C2-L-058). `path` is an RFC 6901 pointer, empty for the whole value;
 * `reason` is one code of the row in `data/errors.json` (C2-T-080). The detail goes to the message only.
 */
final class CarveLayoutError extends UnexpectedValueException implements CarveException
{
    public function __construct(
        public readonly string $path,
        public readonly LayoutErrorReason $reason,
        string $detail = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(($detail === '' ? $reason->value : $detail) . ' at ' . ($path === '' ? '/' : $path), 0, $previous);
    }
}
