<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use WeakMap;

/**
 * A tree in which no node object stands in two places: each later place of a node gets a deep copy, as the engine
 * copies a node a transform result holds twice. Results written by node identity then reach one place each.
 *
 * @internal
 */
final class DistinctNodes
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $seen;

    private bool $twice = false;

    public function of(Document $doc): Document
    {
        $this->seen = new WeakMap();

        return (new ChildListRewriter($this->distinct(...)))->document($doc);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function distinct(array $items, ChildSlot $slot): array
    {
        $out = [];
        foreach ($items as $item) {
            if (isset($this->seen[$item])) {
                $item = $this->copy($item);
            }
            $this->seen[$item] = true;
            // A caption is the one child a node holds outside a list, which the rewriter does not edit.
            $caption = $this->captionOf($item);
            if ($caption !== null && isset($this->seen[$caption])) {
                $caption = $this->copy($caption);
                assert($caption instanceof Caption);
                $item = $this->withCaption($item, $caption);
            }
            if ($caption !== null) {
                $this->seen[$caption] = true;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Whether a node object stands in two places below the roots, or is one of them twice.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $roots
     */
    public function shared(array $roots): bool
    {
        $this->seen = new WeakMap();
        $this->twice = false;
        $this->noted($roots, ChildSlot::Children);
        $rewriter = new ChildListRewriter($this->noted(...));
        foreach ($roots as $root) {
            $rewriter->rewrite($root);
            if ($this->twice) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function noted(array $items, ChildSlot $slot): array
    {
        foreach ($items as $item) {
            $caption = $this->captionOf($item);
            if (isset($this->seen[$item]) && !$item instanceof Text || $caption !== null && isset($this->seen[$caption])) {
                $this->twice = true;
            }
            $this->seen[$item] = true;
            if ($caption !== null) {
                $this->seen[$caption] = true;
            }
        }

        return $items;
    }

    private function copy(Node $node): Node
    {
        return (new ChildListRewriter($this->cloned(...)))->rewrite($this->fresh($node));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cloned(array $items, ChildSlot $slot): array
    {
        return array_map($this->fresh(...), $items);
    }

    /**
     * A new object for the node and for its caption.
     */
    private function fresh(Node $node): Node
    {
        $caption = $this->captionOf($node);

        return $caption === null ? clone $node : $this->withCaption($node, clone $caption);
    }

    private function captionOf(Node $node): ?Caption
    {
        return match (true) {
            $node instanceof Paragraph, $node instanceof CodeBlock, $node instanceof BlockQuote,
            $node instanceof FigureGroup, $node instanceof Table, $node instanceof IncludeNode => $node->caption,
            default => null,
        };
    }

    private function withCaption(Node $node, Caption $caption): Node
    {
        return match (true) {
            $node instanceof Paragraph, $node instanceof CodeBlock, $node instanceof BlockQuote,
            $node instanceof FigureGroup, $node instanceof Table, $node instanceof IncludeNode => $node->withCaption($caption),
            default => $node,
        };
    }
}
