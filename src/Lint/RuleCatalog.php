<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Generated\Tables;

/**
 * Codes selectable in lint, including findings from its parse (C2-T-031).
 *
 * @internal
 */
final class RuleCatalog
{
    public function accepts(string $code): bool
    {
        return isset(Tables::LINT_CATALOG[$code]) || (Tables::DIAGNOSTICS[$code][1] ?? null) === 'parse';
    }
}
