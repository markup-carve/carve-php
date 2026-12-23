<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Lint\LabelAnswers;

/**
 * A resolved parse and its source-layout facts for lint callers that also inspect the document (C2-T-005
 * `prepareLint`). Pass it to `Carve::lint()`.
 */
final class PreparedLint
{
    private ?LabelAnswers $labelAnswers = null;

    /**
     * @internal Built by `Carve::prepareLint()`.
     */
    public function __construct(
        public readonly LayoutResult $parsed,
        public readonly string $source,
        public readonly Options $options,
    ) {
    }

    /**
     * The tree of the prepared parse, with positions.
     */
    public function document(): Document
    {
        return $this->parsed->tree;
    }

    /**
     * @internal
     */
    public function labelAnswers(): LabelAnswers
    {
        return $this->labelAnswers ??= new LabelAnswers();
    }
}
