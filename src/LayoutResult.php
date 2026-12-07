<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The tree of a parse and its source-layout record (source-layout.md), which the caller asked for (C2-L-001).
 */
final readonly class LayoutResult
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics The include failures the cap held back (C2-T-024).
     */
    public function __construct(
        public Document $tree,
        public Layout $layout,
        public array $diagnostics,
        public int $suppressedDiagnostics = 0,
    ) {
    }
}
