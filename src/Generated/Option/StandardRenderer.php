<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\CarveOptionError;

/**
 * A standard extension renderer, optionally configured with a mode or locale.
 *
 */
final readonly class StandardRenderer
{
    public function __construct(public ?string $mode = null, public ?string $locale = null)
    {
        if ($mode !== null && $locale !== null) {
            throw new CarveOptionError('renderers', 'one standard renderer setting at a time');
        }
    }

    /** @return string|array{standard: array{mode: string}|array{locale: string}} */
    public function toLegacy(): string|array
    {
        if ($this->mode !== null) {
            return ['standard' => ['mode' => $this->mode]];
        }
        if ($this->locale !== null) {
            return ['standard' => ['locale' => $this->locale]];
        }

        return 'standard';
    }
}
