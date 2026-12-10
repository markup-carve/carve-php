<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The tree and layout record of an edited source that reused the previous tree, and how many bytes it parsed.
 *
 * @internal
 */
final readonly class EditorReparse
{
    public function __construct(
        public Document $tree,
        public Layout $layout,
        public int $parsedBytes,
    ) {
    }
}
