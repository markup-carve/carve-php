<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A caller's HTML node or depth budget was exceeded before an import result could be returned.
 */
final class ImportLimitError extends ImportInputError
{
    public readonly string $limit;

    /**
     * @param string $limit `nodes` or `depth`.
     */
    public function __construct(string $limit = 'nodes')
    {
        parent::__construct('HTML import ' . $limit . ' limit exceeded');
        $this->limit = $limit;
    }
}
