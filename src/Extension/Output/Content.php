<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-083: tree nodes the core renders with all of its checks, as blocks at `depth` or as inlines. `RenderHost::blocks()`
 * and `RenderHost::inlines()` return one.
 */
final readonly class Content implements OutputNode
{
    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $block
     * @param int $depth The block indent in two-space units (C2-H-042) of blocks after the first line.
     */
    public function __construct(public array $nodes, public bool $block, public int $depth = 0)
    {
    }
}
