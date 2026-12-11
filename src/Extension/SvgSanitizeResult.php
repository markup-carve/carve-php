<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The result of `SvgSanitizer::sanitize()`, the same as carve-js `SanitizeResult`. `ok` is true when the input is one
 * well-formed `<svg>` root; when it is false, `svg` is empty and a caller shows the source as text, never the input.
 */
final readonly class SvgSanitizeResult
{
    public function __construct(public string $svg, public bool $ok)
    {
    }
}
