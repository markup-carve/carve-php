<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Inline\ArrowRuns;

/**
 * @internal
 */
final class CanonicalArrows
{
    public function source(?SmartPunctuationKind $kind, string $authored): string
    {
        return (new ArrowRuns())->canonicalSource($kind) ?? $authored;
    }
}
