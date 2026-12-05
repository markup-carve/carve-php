<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Generated\Options;

/**
 * A resolved parse and its source-layout facts for lint callers that also inspect the document.
 */
final readonly class PreparedLint
{
    public function __construct(
        public LayoutResult $parsed,
        public string $source,
        public Options $options,
    ) {
    }

    public function document(): Node
    {
        return $this->parsed->tree;
    }
}
