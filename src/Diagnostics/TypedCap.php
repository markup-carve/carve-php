<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Caps typed parse diagnostics after all block, inline and resolver findings are collected.
 *
 * @internal
 */
final class TypedCap
{
    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\TypedDiagnostic> $entries
     * @param \MarkupCarve\Carve\EngineOptions $options
     *
     * @return array{list<\MarkupCarve\Carve\Diagnostics\TypedDiagnostic>, int}
     */
    public function apply(array $entries, Options $options): array
    {
        $kept = [];
        $suppressed = 0;
        $causes = 0;
        foreach ($entries as $entry) {
            if (isset(Tables::INCLUDE_CAUSE_CODES[$entry->code->value]) && $causes++ >= $options->includeDiagnostics) {
                $suppressed++;

                continue;
            }
            $kept[] = $entry;
        }

        return [$kept, $suppressed];
    }
}
