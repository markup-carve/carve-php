<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

final class PreparedLint
{
    /**
     * @param \MarkupCarve\Carve\Node $document
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string $source
     * @param int $suppressedDiagnostics
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\LayoutResult $layout
     */
    public function __construct(
        public readonly Node $document,
        public readonly array $diagnostics,
        public readonly int $suppressedDiagnostics,
        public readonly string $source,
        public readonly array $options,
        public readonly LayoutResult $layout,
    ) {
    }
}
