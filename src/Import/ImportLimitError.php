<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A caller's HTML node budget was exceeded before an import result could be returned.
 */
final class ImportLimitError extends ImportInputError
{
    public readonly string $limit;

    public function __construct()
    {
        parent::__construct('HTML import nodes limit exceeded');
        $this->limit = 'nodes';
    }
}
