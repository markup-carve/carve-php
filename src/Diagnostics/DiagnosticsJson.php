<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Internal engine type: the `diagnostics` member of a result's JSON shape.
 *
 * @internal
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
trait DiagnosticsJson
{
    /**
     * @return array<DiagnosticJson>
     */
    private function diagnosticsJson(): array
    {
        $out = [];
        foreach ($this->diagnostics as $entry) {
            $out[] = $entry->jsonSerialize();
        }

        return $out;
    }
}
