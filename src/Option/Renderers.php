<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use MarkupCarve\Carve\EngineOptions as LegacyOptions;
use MarkupCarve\Carve\Generated\OptionArrays;

/**
 * Named extension renderer registrations (C2-H-123).
 */
final readonly class Renderers
{
    /**
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer|\Closure|\MarkupCarve\Carve\Option\StandardRenderer> $byName
     */
    public function __construct(public array $byName = [])
    {
        LegacyOptions::from(['renderers' => (new OptionArrays())->renderers($this)]);
    }
}
