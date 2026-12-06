<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * Where a readonly document of `Carve::parse()` came from: its source when positions were kept, and the heading id
 * mode the typed parse resolved it with (null after the engine parse).
 *
 * @internal
 */
final readonly class ParseOrigin
{
    public function __construct(public ?string $source, public ?string $headingIds)
    {
    }
}
