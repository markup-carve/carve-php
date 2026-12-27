<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use JsonSerializable;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;

/**
 * The HTML of a render and the entries of its parse and render-loss channels.
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class RenderResult implements JsonSerializable
{
    use DiagnosticsJson;

    /**
     * @param string $html
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics The entries a cap held back (C2-T-024, C2-H-205).
     * @param bool $rawHtmlEscaped Whether `html` holds raw HTML in its escaped form (C2-H-052).
     */
    public function __construct(
        public string $html,
        public array $diagnostics,
        public int $suppressedDiagnostics = 0,
        public bool $rawHtmlEscaped = false,
    ) {
    }

    /**
     * The JSON shape of the result (C2-T-005).
     *
     * @return array{html: string, diagnostics: array<DiagnosticJson>, suppressedDiagnostics: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'html' => $this->html,
            'diagnostics' => $this->diagnosticsJson(),
            'suppressedDiagnostics' => $this->suppressedDiagnostics,
        ];
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value, $this->diagnostics);
    }
}
