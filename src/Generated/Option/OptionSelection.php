<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Presence bits for named options; a default value can still have been supplied explicitly.
 *
 * @internal
 */
abstract readonly class OptionSelection
{
    private int $providedMask;

    protected function __construct(int $mask)
    {
        $this->providedMask = $mask;
    }

    protected function selectionMask(): int
    {
        return $this->providedMask;
    }

    protected function selected(int $index): bool
    {
        return ($this->providedMask & (1 << $index)) !== 0;
    }
}
