<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * Why an include region selects nothing (C2-N-041). `message()` is the reason text of `include-region-invalid`, the
 * text carve-js `includeRegion()` gives as `reason`.
 */
enum RegionError: string
{
    case Malformed = 'malformed';
    case Missing = 'missing';

    public function message(): string
    {
        return match ($this) {
            self::Malformed => 'has a malformed or unmatched marker in the file',
            self::Missing => 'is not opened in the file',
        };
    }
}
