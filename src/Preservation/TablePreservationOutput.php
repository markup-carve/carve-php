<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

/**
 * C2-T-075: the output and diagnostics of the target renderer, with the table report of the same tree.
 */
final class TablePreservationOutput
{
    /**
     * @param string $output
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Preservation\TablePreservationReport $preservation
     */
    public function __construct(
        public readonly string $output,
        public readonly array $diagnostics,
        public readonly TablePreservationReport $preservation,
    ) {
    }
}
