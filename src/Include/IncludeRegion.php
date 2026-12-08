<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * A region of an included file as `@region:name` selects it (C2-N-037 to C2-N-043): its text and its 1-based first
 * and last line, or the reason the directive reports `include-region-invalid`. An empty region ends one line before
 * it starts; a refused one has no text and lines 0.
 */
final readonly class IncludeRegion
{
    private function __construct(
        public bool $ok,
        public string $text,
        public int $start,
        public int $end,
        public ?RegionError $reason,
    ) {
    }

    public static function selected(string $text, int $start, int $end): self
    {
        return new self(true, $text, $start, $end, null);
    }

    public static function refused(RegionError $reason): self
    {
        return new self(false, '', 0, 0, $reason);
    }
}
