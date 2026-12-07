<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Json\TypedNodeMap;

/**
 * The helpers of a render host on the engine path: each readonly node a renderer hands back goes to the engine node
 * it came from before the core helper renders it.
 *
 * @internal
 */
final class TypedRenderHelpers
{
    /**
     * @param \Closure(array<\MarkupCarve\Carve\Node>, int=): string $blocks
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $inlines
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $plainText
     * @param \Closure(\MarkupCarve\Carve\Node, bool, bool, string|null): string $attributes
     * @param \MarkupCarve\Carve\Json\TypedNodeMap $map
     */
    public function __construct(
        private readonly Closure $blocks,
        private readonly Closure $inlines,
        private readonly Closure $plainText,
        private readonly Closure $attributes,
        private readonly TypedNodeMap $map,
    ) {
    }

    public function attributes(TypedNode $node, bool $block = true, bool $bare = false, ?string $element = null): string
    {
        return ($this->attributes)($this->map->engineNode($node), $block, $bare, $element);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $depth
     *
     * @return string
     */
    public function blocks(array $nodes, int $depth = 0): string
    {
        return ($this->blocks)($this->engine($nodes), $depth);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return string
     */
    public function inlines(array $nodes): string
    {
        return ($this->inlines)($this->engine($nodes));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return string
     */
    public function plainText(array $nodes): string
    {
        return ($this->plainText)($this->engine($nodes));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function engine(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node instanceof TypedNode) {
                $out[] = $this->map->engineNode($node);
            }
        }

        return $out;
    }
}
