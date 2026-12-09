<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use WeakMap;

/**
 * C2-X-032: the engine resolves a claimed node's fallback after the claims and never enters its slots, so a slot
 * copy keeps the parse's state. The typed parse resolved the body before the claims; this clears what the resolve
 * wrote into the copies.
 *
 * @internal
 */
final class UnresolvedSlots
{
    private ChildListRewriter $rewriter;

    /**
     * The nodes of the claimed node: a node the transform built itself keeps its fields.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $copied;

    public function __construct(Node $claimed)
    {
        $this->rewriter = new ChildListRewriter($this->edit(...));
        $this->copied = new WeakMap();
        foreach ((new NodeWalker($claimed))->walk() as $node) {
            $this->copied[$node] = true;
        }
    }

    public function of(BlockExtension|InlineExtension $node): BlockExtension|InlineExtension
    {
        $slots = $node->slots;
        if ($slots === null) {
            return $node;
        }
        $items = [];
        foreach ($slots->items as $name => $list) {
            $items[$name] = $this->rewriter->list($list, ChildSlot::Slots, Node::class);
        }

        return $items === $slots->items ? $node : $node->withSlots(new NodeSlots($items));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edit(array $items, ChildSlot $slot): array
    {
        return array_map(fn (Node $node): Node => isset($this->copied[$node]) ? $this->unresolved($node) : $node, $items);
    }

    private function unresolved(Node $node): Node
    {
        return match (true) {
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $node->number === null ? $node : $node->withNumber(null),
            $node instanceof Heading => $node->generatedId === null ? $node : $node->withGeneratedId(null),
            $node instanceof CaptionNumber => $node->n === null ? $node : $node->withN(null),
            $node instanceof Math => $node->numberPrefix === null || $node->number === null ? $node : $node->withNumber(null),
            default => $this->unreferenced($node),
        };
    }

    /**
     * The targets of reference links and images, cross-references and table columns.
     */
    private function unreferenced(Node $node): Node
    {
        return match (true) {
            $node instanceof Link => $node->key === null || $node->namespace !== 'link' ? $node : $node->withHref(null)->withTooltip(null),
            $node instanceof Image => $node->key === null || $node->namespace !== 'link' ? $node : $node->withSrc(null)->withTooltip(null),
            $node instanceof Xref => $node->href === null ? $node : $node->withHref(null),
            $node instanceof TableColumn => $node->resolvedAlign === null && $node->resolvedValign === null
                ? $node
                : $node->withResolvedAlign(null)->withResolvedValign(null),
            default => $node,
        };
    }
}
