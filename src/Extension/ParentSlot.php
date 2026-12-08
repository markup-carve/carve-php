<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-002: the extension and the slot of it that alone may hold a node of this extension.
 */
final readonly class ParentSlot
{
    public function __construct(public string $name, public string $slot)
    {
    }
}
