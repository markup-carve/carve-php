<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use JsonSerializable;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;

/**
 * The entries of a lint run in source order, from the parse and the lint channels.
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class LintResult implements JsonSerializable
{
    use DiagnosticsJson;

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics The include failures the cap held back (C2-T-024).
     */
    public function __construct(public array $diagnostics, public int $suppressedDiagnostics = 0)
    {
    }

    /**
     * The JSON shape of the result (C2-T-005).
     *
     * @return array{diagnostics: array<DiagnosticJson>, suppressedDiagnostics: int}
     */
    public function jsonSerialize(): array
    {
        return ['diagnostics' => $this->diagnosticsJson(), 'suppressedDiagnostics' => $this->suppressedDiagnostics];
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $entry): string => $entry->code->value, $this->diagnostics);
    }
}
