<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;
use MarkupCarve\Carve\Json\TreeJsonValue;

/**
 * The tree of a parse and the entries of its parse channel.
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class ParseResult implements JsonSerializable
{
    use DiagnosticsJson;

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

    /**
     * The JSON shape of the result (C2-T-005): `tree` as `Carve::encodeTree()` gives it.
     *
     * @return array{tree: \stdClass, diagnostics: array<DiagnosticJson>, suppressedDiagnostics: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'tree' => (new TreeJsonValue())->of($this->tree),
            'diagnostics' => $this->diagnosticsJson(),
            'suppressedDiagnostics' => $this->suppressedDiagnostics,
        ];
    }
}
