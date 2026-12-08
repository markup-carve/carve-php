<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-083: its children in order, with no element around them.
 */
final readonly class Fragment implements OutputNode
{
    /**
     * @param array<\MarkupCarve\Carve\Extension\Output\OutputNode> $children
     */
    public function __construct(public array $children = [])
    {
    }
}
