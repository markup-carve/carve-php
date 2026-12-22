<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Html\Typed\TypedExtensionView;

/**
 * C2-X-082: the group and the individual panel must see the same captioned fence.
 *
 * @internal
 */
final class PanelView
{
    private TypedExtensionView $view;

    public function __construct()
    {
        $this->view = new TypedExtensionView([]);
    }

    public function of(BlockExtension|FigureGroup $node): Node
    {
        if ($node instanceof BlockExtension) {
            return $this->fence($node) ?? $node;
        }

        $children = $node->children;
        foreach ($children as $index => $child) {
            if ($child instanceof BlockExtension) {
                $children[$index] = $this->fence($child) ?? $child;
            }
        }

        return $children === $node->children ? $node : $node->withChildren($children);
    }

    private function fence(BlockExtension $node): ?CodeBlock
    {
        $fence = $this->view->captionedFence($node);

        return $fence?->withAttrs($node->attrs ?? $fence->attrs)->withPos($node->pos);
    }
}
