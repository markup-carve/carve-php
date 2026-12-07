<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\LayoutResult;

/**
 * A source with the tree and source-layout record of one `Carve::parseWithLayout()` call (C2-T-066).
 */
final class SourceSnapshot
{
    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<string, mixed> $layout
     */
    public function __construct(
        public readonly string $source,
        public readonly Document $tree,
        public readonly array $layout,
    ) {
    }

    public static function fromLayout(string $source, LayoutResult $parsed): self
    {
        return new self($source, $parsed->tree, $parsed->layout);
    }
}
