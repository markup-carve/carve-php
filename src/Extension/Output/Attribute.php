<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-083: one `[name, value]` pair of an element; `true` writes the bare name, a string `name="value"`.
 */
final readonly class Attribute
{
    public function __construct(public string $name, public string|true $value)
    {
    }
}
