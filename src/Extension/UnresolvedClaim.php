<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Resolve\ResolveResults;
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

    /**
     * The transform built a node the resolve would still fill, so the tree resolves again after the claims.
     */
    public bool $built = false;

    private ResolveResults $results;

    public function __construct(Node $claimed)
    {
        $this->results = new ResolveResults();
        $this->originals = new WeakMap();
        $this->known = new WeakMap();
        $this->view = (new ChildListRewriter($this->cleared(...)))->rewrite($this->results->cleared($claimed));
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
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node\Div, string> $names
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
     * Whether a node is one of the claimed node or of its view.
     */
    public function holds(Node $node): bool
    {
        return isset($this->known[$node]);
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
     * the transform built that the resolve would still fill sets `$built`.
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
        return array_map($this->results->cleared(...), $items);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function restored(array $items, ChildSlot $slot): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!$this->built && !isset($this->known[$item]) && $this->results->pending($item)) {
                $this->built = true;
            }
            $out[] = $this->originals[$item] ?? $item;
        }

        return $out;
    }
}
