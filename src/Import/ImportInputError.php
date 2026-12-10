<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use RuntimeException;
use Throwable;

/**
 * C2-M-006: an input the importer refuses; the command line reports it as `import-input-invalid`. `from` is the
 * format of the import, `reason` one code of the row in `data/errors.json` (C2-T-080).
 */
final class ImportInputError extends RuntimeException implements CarveException
{
    public function __construct(
        public readonly ImportFormat $from,
        public readonly ImportInputReason $reason,
        string $detail,
        ?Throwable $previous = null,
    ) {
        parent::__construct($detail, 0, $previous);
    }

    /**
     * The same refusal under the format of the import that read through HTML.
     *
     * @internal
     */
    public function withFrom(ImportFormat $from): self
    {
        return $from === $this->from ? $this : new self($from, $this->reason, $this->getMessage(), $this);
    }
}
