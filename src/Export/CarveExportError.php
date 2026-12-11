<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\CarveException;
use RuntimeException;

/**
 * Thrown under `strictLosses` when an export lost something. `diagnostics` holds the losses `maxLosses` keeps and
 * `suppressedDiagnostics` counts the others, so the total is their sum.
 */
final class CarveExportError extends RuntimeException implements CarveException
{
    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics
     */
    public function __construct(public readonly array $diagnostics, public readonly int $suppressedDiagnostics = 0)
    {
        $codes = implode(', ', array_map(static fn ($d): string => $d->code->value, $diagnostics));
        $count = count($diagnostics) + $suppressedDiagnostics;
        parent::__construct(
            'the export lost ' . $count . ' construct' . ($count === 1 ? '' : 's') . ($codes === '' ? '' : ': ' . $codes),
        );
    }
}
