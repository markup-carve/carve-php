<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * Where a readonly document of `Carve::parse()` came from: its source when positions were kept, the heading id mode
 * it was resolved with (null after an engine parse that may hold what the readonly renderer does not read), and
 * whether includes were expanded into it.
 *
 * @internal
 */
final readonly class ParseOrigin
{
    public function __construct(public ?string $source, public ?string $headingIds, public bool $includes = false)
    {
    }
}
