<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;

/**
 * C2-X-035: the fallback that a standard renderer chooses for its node, written as the host writes it without a renderer.
 *
 * @internal
 */
final readonly class NodeFallback
{
    public function __construct(private RenderHost $host)
    {
    }

    /**
     * C2-H-017: an attribute that the renderer drops still counts, so the element stays without it.
     */
    private function needsElement(BlockExtension|InlineExtension $node): bool
    {
        return $node->attrs !== null || $node->lang !== null || $node->dir !== null;
    }

    public function of(BlockExtension|InlineExtension $node): OutputNode
    {
        return $node instanceof InlineExtension ? $this->inline($node) : $this->block($node);
    }

    private function inline(InlineExtension $node): OutputNode
    {
        $content = $this->host->inlines($node->fallback ?? []);
        $attributes = $this->host->attributes($node);

        return $attributes === [] && !$this->needsElement($node) ? $content : new Element('span', $attributes, [$content]);
    }

    private function block(BlockExtension $node): OutputNode
    {
        $attributes = $this->host->attributes($node, AttributeMode::Block);
        // A source line alone needs no div.
        if (!$this->needsElement($node) && $attributes == $this->host->attributes($node, AttributeMode::Bare)) {
            return $this->host->blocks($node->fallback, $this->host->blockDepth);
        }

        return new Element('div', $attributes, [
            new Text("\n"),
            $this->host->blocks($node->fallback, $this->host->blockDepth + 1),
            new Text("\n" . str_repeat('  ', $this->host->blockDepth)),
        ]);
    }
}
