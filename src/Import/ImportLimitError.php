<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use RuntimeException;

/**
 * An import past the caller's budget (C2-M-114): `option` names the budget, `limit` its value (C2-T-080). The command
 * line reports it as `import-input-invalid`.
 */
final class ImportLimitError extends RuntimeException implements CarveException
{
    public function __construct(
        public readonly ImportFormat $from,
        public readonly ImportLimitOption $option,
        public readonly int $limit,
    ) {
        parent::__construct($from->value . ' import exceeds ' . $option->value . ' ' . $limit);
    }
}
