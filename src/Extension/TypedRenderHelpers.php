<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Json\TypedNodeMap;

/**
 * The child-list helpers of a render host for a renderer that takes readonly nodes: each node goes back to the engine
 * node it came from before the core helper renders it.
 *
 * @internal
 */
final class TypedRenderHelpers
{
    /**
     * @param \Closure(array<\MarkupCarve\Carve\Node>, int=): string $blocks
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $inlines
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $plainText
     * @param \MarkupCarve\Carve\Json\TypedNodeMap $map
     */
    public function __construct(
        private readonly Closure $blocks,
        private readonly Closure $inlines,
        private readonly Closure $plainText,
        private readonly TypedNodeMap $map,
    ) {
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node> $nodes
     * @param int $depth
     *
     * @return string
     */
    public function blocks(array $nodes, int $depth = 0): string
    {
        return ($this->blocks)($this->map->engineNodes($nodes), $depth);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node> $nodes
     *
     * @return string
     */
    public function inlines(array $nodes): string
    {
        return ($this->inlines)($this->map->engineNodes($nodes));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node> $nodes
     *
     * @return string
     */
    public function plainText(array $nodes): string
    {
        return ($this->plainText)($this->map->engineNodes($nodes));
    }
}
