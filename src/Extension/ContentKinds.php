<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;

/**
 * The nodes of one kind in a slot or fallback list, which the tree types as plain nodes, for `RenderHost::blocks()`
 * and `inlines()`; the standard renderers render a valid tree, so nothing is dropped there.
 *
 * @internal
 */
final readonly class ContentKinds
{
    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function __construct(private array $nodes)
    {
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function blocks(): array
    {
        $out = [];
        foreach ($this->nodes as $node) {
            if ($node instanceof BlockContent) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function inlines(): array
    {
        $out = [];
        foreach ($this->nodes as $node) {
            if ($node instanceof InlineContent) {
                $out[] = $node;
            }
        }

        return $out;
    }
}
