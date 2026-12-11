<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * Internal engine type.
 *
 * @internal
 */
final readonly class LintResult
{
    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics
     */
    public function __construct(public array $diagnostics, public int $suppressedDiagnostics = 0)
    {
    }

    /**
     * @return list<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $entry): string => $entry->code->value, $this->diagnostics);
    }
}
