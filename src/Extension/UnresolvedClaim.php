<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use WeakMap;

/**
 * carve-php#7028: a source claim transform gets the claimed node before reference resolution (C2-X-005, C2-A-106),
 * but the typed parse resolved the tree before its claims. This is the node with what the resolve wrote cleared, and
 * maps the copies a transform keeps back to the resolved nodes where the tree resolves them after the claims (C2-X-032).
 *
 * @internal
 */
final class UnresolvedClaim
{
    public readonly Node $view;

    /**
     * The resolved node of each copy in the view.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $originals;

    /**
     * Every node of the claimed node and of its view.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $known;

    public function __construct(Node $claimed)
    {
        $this->originals = new WeakMap();
        $this->known = new WeakMap();
        $this->view = (new ChildListRewriter($this->cleared(...)))->rewrite($this->unresolved($claimed));
        $views = (new NodeWalker($this->view))->walk();
        foreach ((new NodeWalker($claimed))->walk() as $node) {
            $copy = $views->current();
            $views->next();
            $this->known[$node] = true;
            if ($copy !== $node) {
                $this->known[$copy] = true;
                $this->originals[$copy] = $node;
            }
        }
    }

    /**
     * Gives each div copy its original's source name, so a claim below a copy the transform keeps finds it.
     *
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Generated\Div, string> $names
     */
    public function nameCopies(WeakMap $names): void
    {
        foreach ($this->originals as $copy => $original) {
            if ($copy instanceof Div && $original instanceof Div && isset($names[$original])) {
                $names[$copy] = $names[$original];
            }
        }
    }

    /**
     * Records the copy the view holds of each node it does not hold as it is.
     */
    public function moveCopies(ClaimMoves $moves): void
    {
        foreach ($this->originals as $copy => $original) {
            $moves->copied($original, $copy);
        }
    }

    /**
     * The resolved node of a node in the view.
     */
    public function original(Node $node): Node
    {
        return $this->originals[$node] ?? $node;
    }

    /**
     * The transform's result with each copy it kept replaced by the resolved node, where the engine resolves after
     * the claims: a parse resolves only the fallback, a render view all but the slots, a render the whole node. A node
     * the transform built that the resolve would still fill throws `TypedClaimFallback`.
     */
    public function resolved(BlockExtension|InlineExtension $node, SlotCopies $mode): BlockExtension|InlineExtension
    {
        $rewriter = new ChildListRewriter(
            $this->restored(...),
            $mode === SlotCopies::View ? [ChildSlot::Slots] : [],
            enter: fn (Node $inside): bool => !isset($this->known[$inside]) || isset($this->originals[$inside]),
        );
        if ($mode !== SlotCopies::Unresolved) {
            $out = $rewriter->rewrite($node);
            assert($out instanceof BlockExtension || $out instanceof InlineExtension);

            return $out;
        }
        if ($node instanceof BlockExtension) {
            return $node->withFallback($rewriter->list($node->fallback, ChildSlot::Fallback, BlockContent::class));
        }

        return $node->withFallback($rewriter->optionalList($node->fallback, ChildSlot::Fallback, InlineContent::class));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cleared(array $items, ChildSlot $slot): array
    {
        return array_map($this->unresolved(...), $items);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @throws \MarkupCarve\Carve\Extension\TypedClaimFallback
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function restored(array $items, ChildSlot $slot): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!isset($this->known[$item]) && $this->pending($item)) {
                throw new TypedClaimFallback();
            }
            $out[] = $this->originals[$item] ?? $item;
        }

        return $out;
    }

    /**
     * A node the resolve would write to: one the transform built carries no result of it yet.
     */
    private function pending(Node $node): bool
    {
        return match (true) {
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $node->number === null,
            $node instanceof Heading => $node->generatedId === null,
            $node instanceof CaptionNumber => $node->n === null,
            $node instanceof Math => $node->numberPrefix !== null && $node->number === null,
            $node instanceof Link => $node->key !== null && $node->namespace === 'link' && $node->href === null,
            $node instanceof Image => $node->key !== null && $node->namespace === 'link' && $node->src === null,
            $node instanceof Xref => $node->href === null,
            default => false,
        };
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
