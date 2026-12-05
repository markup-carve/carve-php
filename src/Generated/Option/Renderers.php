<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * Named extension renderer registrations (C2-H-123).
 *
 * @internal
 */
final readonly class Renderers
{
    /** @param array<string, Closure|StandardRenderer> $byName */
    public function __construct(public array $byName = [])
    {
        LegacyOptions::from(['renderers' => $this->toArray()]);
    }

    /** @return array<string, Closure|string|array{standard: array{mode: string}|array{locale: string}}> */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->byName as $name => $renderer) {
            $out[$name] = $renderer instanceof Closure ? $renderer : $renderer->toLegacy();
        }

        return $out;
    }
}
