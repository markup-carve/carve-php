<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use JsonSerializable;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;

/**
 * The source the writer gives and its render-loss report (C2-W-134).
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class WriteResult implements JsonSerializable
{
    use DiagnosticsJson;

    /**
     * @param string $source
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(public string $source, public array $diagnostics)
    {
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value, $this->diagnostics);
    }

    /**
     * The JSON shape of the result (C2-T-005).
     *
     * @return array{source: string, diagnostics: array<DiagnosticJson>}
     */
    public function jsonSerialize(): array
    {
        return [
            'source' => $this->source,
            'diagnostics' => $this->diagnosticsJson(),
        ];
    }
}
