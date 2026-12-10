<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * Named extension renderer registrations (C2-H-123).
 *
 */
final readonly class Renderers
{
    /** @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer|Closure|StandardRenderer> $byName */
    public function __construct(public array $byName = [])
    {
        LegacyOptions::from(['renderers' => (new OptionArrays())->renderers($this)]);
    }
}
