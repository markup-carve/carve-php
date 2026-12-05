<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\OptionError;

/**
 * A standard extension renderer, optionally configured with a mode or locale.
 *
 * @internal
 */
final readonly class StandardRenderer
{
    public function __construct(public ?string $mode = null, public ?string $locale = null)
    {
        if ($mode !== null && $locale !== null) {
            throw new OptionError('option renderers: one standard renderer setting at a time', path: '/renderers');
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
