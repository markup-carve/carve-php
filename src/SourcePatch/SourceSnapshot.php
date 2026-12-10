<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Layout\Layout;

/**
 * A source with the tree and source-layout record of one `Carve::parseWithLayout()` call (C2-T-066).
 */
final class SourceSnapshot
{
    public function __construct(
        public readonly string $source,
        public readonly Document $tree,
        public readonly Layout $layout,
    ) {
    }
}
