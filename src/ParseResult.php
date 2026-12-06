<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * The tree of a parse and the entries of its parse channel.
 */
final readonly class ParseResult
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics The entries a cap held back (C2-T-024, C2-H-205).
     */
    public function __construct(
        public Document $tree,
        public array $diagnostics,
        public int $suppressedDiagnostics = 0,
    ) {
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code, $this->diagnostics);
    }
}
