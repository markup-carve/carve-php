<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use InvalidArgumentException;
use Throwable;

/**
 * An option or argument a call refuses (C2-H-137, C2-T-005). `option` is the name `options.json` or the clause gives
 * it, `path` is `/` and that name with the pointer into a nested value below it, `reason` one code of the row in
 * `data/errors.json` (C2-T-080).
 */
final class CarveOptionError extends InvalidArgumentException implements CarveException
{
    public readonly string $path;

    public function __construct(
        public readonly string $option,
        string $detail,
        public readonly OptionErrorReason $reason = OptionErrorReason::InvalidValue,
        string $below = '',
        ?Throwable $previous = null,
    ) {
        $this->path = '/' . str_replace(['~', '/'], ['~0', '~1'], $option) . $below;
        parent::__construct('option ' . $option . ': ' . $detail, 0, $previous);
    }
}
