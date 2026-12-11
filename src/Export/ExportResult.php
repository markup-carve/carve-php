<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use JsonSerializable;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;

/**
 * What an export returns: its text and the losses of the run, entries of the `render-loss` channel with the pointer of
 * their node.
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class ExportResult implements JsonSerializable
{
    use DiagnosticsJson;

    /**
     * @param string $output
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The losses `maxLosses` keeps, the first ones in order.
     * @param int $suppressedDiagnostics The losses past `maxLosses`, counted and not kept (C2-H-205).
     */
    public function __construct(
        public string $output,
        public array $diagnostics,
        public int $suppressedDiagnostics = 0,
    ) {
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value, $this->diagnostics);
    }

    /**
     * The JSON shape of the result.
     *
     * @return array{output: string, diagnostics: array<DiagnosticJson>, suppressedDiagnostics: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'output' => $this->output,
            'diagnostics' => $this->diagnosticsJson(),
            'suppressedDiagnostics' => $this->suppressedDiagnostics,
        ];
    }
}
