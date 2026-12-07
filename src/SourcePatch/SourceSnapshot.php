<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\Generated\Document;

/**
 * A source with the tree and source-layout record of one `Carve::parseWithLayout()` call (C2-T-066).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class SourceSnapshot
{
    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<string, Json> $layout
     */
    public function __construct(
        public readonly string $source,
        public readonly Document $tree,
        public readonly array $layout,
    ) {
    }
}
