<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Presence is represented by the wrapper, so a present null differs from no context.
 *
 * @phpstan-type HostContextValue array<array-key, HostContextValue>|scalar|object|null
 */
final readonly class SocialContext
{
    /**
     * @param array<array-key, HostContextValue>|scalar|object|null $value
     */
    public function __construct(public string|int|float|bool|object|array|null $value)
    {
    }
}
