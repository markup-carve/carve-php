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
final class NodeFallback
{
    public static function of(BlockExtension|InlineExtension $node, RenderHost $host): OutputNode
    {
        return $node instanceof InlineExtension ? self::inline($node, $host) : self::block($node, $host);
    }

    private static function inline(InlineExtension $node, RenderHost $host): OutputNode
    {
        $content = $host->inlines($node->fallback ?? []);
        $attributes = $host->attributes($node);

        // An attribute that the writer drops leaves no element behind.
        return $attributes === [] ? $content : new Element('span', $attributes, [$content]);
    }

    private static function block(BlockExtension $node, RenderHost $host): OutputNode
    {
        $attributes = $host->attributes($node, AttributeMode::Block);
        // A source line alone needs no div.
        if ($attributes == $host->attributes($node, AttributeMode::Bare)) {
            return $host->blocks($node->fallback, $host->blockDepth);
        }

        return new Element('div', $attributes, [
            new Text("\n"),
            $host->blocks($node->fallback, $host->blockDepth + 1),
            new Text("\n" . str_repeat('  ', $host->blockDepth)),
        ]);
    }
}
