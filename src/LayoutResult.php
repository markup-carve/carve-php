<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;
use MarkupCarve\Carve\Json\TreeJsonValue;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The tree of a parse and its source-layout record (source-layout.md), which the caller asked for (C2-L-001).
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class LayoutResult implements JsonSerializable
{
    use DiagnosticsJson;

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

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code, $this->diagnostics);
    }

    /**
     * The JSON shape of the result (C2-T-005): `tree` as `Carve::encodeTree()` gives it, `layout` as C2-L-047 gives it.
     *
     * @return array{
     *   tree: \stdClass,
     *   layout: \MarkupCarve\Carve\Layout\Layout,
     *   diagnostics: array<DiagnosticJson>,
     *   suppressedDiagnostics: int,
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'tree' => (new TreeJsonValue())->of($this->tree),
            'layout' => $this->layout,
            'diagnostics' => $this->diagnosticsJson(),
            'suppressedDiagnostics' => $this->suppressedDiagnostics,
        ];
    }
}
