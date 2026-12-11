<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-075: the quote glyphs smart typography writes while an extension that carries them is registered.
 */
final readonly class QuoteGlyphs
{
    public function __construct(
        public string $openDouble,
        public string $closeDouble,
        public string $openSingle,
        public string $closeSingle,
    ) {
    }
}
