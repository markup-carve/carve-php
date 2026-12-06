<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Node;

/**
 * A source with the tree and source-layout record of one `Carve::parseWithLayout()` call (C2-T-066).
 */
final class SourceSnapshot
{
    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Node $tree
     * @param array<string, mixed> $layout
     */
    public function __construct(
        public readonly string $source,
        public readonly Node $tree,
        public readonly array $layout,
    ) {
    }

    public static function fromLayout(string $source, LayoutResult $parsed): self
    {
        return new self($source, $parsed->tree, $parsed->layout);
    }
}
