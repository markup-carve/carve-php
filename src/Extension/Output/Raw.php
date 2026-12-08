<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-086: HTML the host writes unchanged; only a renderer registered with `trustedRaw` may return one.
 */
final readonly class Raw implements OutputNode
{
    public function __construct(public string $html)
    {
    }
}
