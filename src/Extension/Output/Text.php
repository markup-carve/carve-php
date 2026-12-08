<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-083: text, escaped by the host as core text (C2-H-002).
 */
final readonly class Text implements OutputNode
{
    public function __construct(public string $value)
    {
    }
}
