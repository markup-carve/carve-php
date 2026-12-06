<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\TypedSources;

/**
 * A resolved parse and its source-layout facts for lint callers that also inspect the document (C2-T-005
 * `prepareLint`). Pass it to `Carve::lint()`.
 */
final class PreparedLint
{
    private ?Document $document = null;

    /**
     * @internal Built by `Carve::prepareLint()`.
     */
    public function __construct(
        public readonly ParsedLayout $parsed,
        public readonly string $source,
        public readonly Options $options,
    ) {
    }

    /**
     * The tree of the prepared parse, with positions.
     */
    public function document(): Document
    {
        return $this->document ??= TypedSources::typed($this->parsed->tree, $this->source);
    }
}
