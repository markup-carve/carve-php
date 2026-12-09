<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;

/**
 * C2-X-022: a fallback holds no extension node, so each unqualified inline extension a claimed body copied into one is
 * given as the span the renderer writes for it (C2-A-124). The qualified nodes a transform creates in its slots, as the
 * tabs of a group, are lowered too.
 *
 * @internal
 */
final class FallbackLowering
{
    private ?ChildListRewriter $rewriter = null;

    public function of(BlockExtension|InlineExtension $node): BlockExtension|InlineExtension
    {
        if ($node->fallback !== null) {
            $rewriter = $this->rewriter ??= new ChildListRewriter($this->spans(...));
            $fallback = $node instanceof BlockExtension
                ? $rewriter->list($node->fallback, ChildSlot::Fallback, BlockContent::class)
                : $rewriter->list($node->fallback, ChildSlot::Fallback, InlineContent::class);
            if ($fallback !== $node->fallback) {
                $node = $node->withFallback($fallback);
            }
        }
        $slots = $node->slots;
        if ($slots === null) {
            return $node;
        }
        $items = $slots->items;
        foreach ($items as $name => $list) {
            foreach ($list as $i => $child) {
                if (($child instanceof BlockExtension || $child instanceof InlineExtension) && str_contains($child->name, '.')) {
                    $items[$name][$i] = $this->of($child);
                }
            }
        }

        return $items === $slots->items ? $node : $node->withSlots(new NodeSlots($items));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function spans(array $items, ChildSlot $slot): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item instanceof InlineExtension && !str_contains($item->name, '.') ? $this->span($item) : $item;
        }

        return $out;
    }

    private function span(InlineExtension $node): Span
    {
        $classes = ['ext-' . $node->name, ...$node->attrs->classes ?? []];

        return new Span(
            $node->children,
            $node->attrs === null ? new Attributes(classes: $classes) : $node->attrs->withClasses($classes),
            pos: $node->pos,
        );
    }
}
