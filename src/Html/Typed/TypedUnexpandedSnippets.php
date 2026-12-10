<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Snippet\Syntax;
use WeakMap;

/**
 * C2-N-095 on readonly nodes: in a view a document transform returned, a snippet use is written as its source text and
 * a snippet definition the transform added enters no registry; each reports `snippet-unexpanded-transform`.
 *
 * @internal
 */
final class TypedUnexpandedSnippets
{
    /**
     * @var string
     */
    private const CODE = 'snippet-unexpanded-transform';

    /**
     * The definitions among the blocks of the view the transforms were handed and of its expanded includes, read at
     * the first definition a rewrite meets.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition, true>|null
     */
    private ?WeakMap $authored = null;

    /**
     * Their positions: a transform that edits a definition with `with...()` keeps its position, and its mark.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Value\Position, true>
     */
    private WeakMap $positions;

    private ?bool $included = null;

    /**
     * The losses of the last rewrite, in document order.
     *
     * @var array<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public array $losses = [];

    /**
     * The definitions among the blocks of the rewritten view and of its expanded includes.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition, true>
     */
    private WeakMap $top;

    private ?ChildListRewriter $rewriter = null;

    public function __construct(private readonly Document $handed)
    {
        $this->positions = new WeakMap();
        $this->top = new WeakMap();
    }

    /**
     * The handed view defines a snippet in an expanded include, whose copies resolve in the scopes around that file
     * (C2-N-092).
     */
    public function included(): bool
    {
        if ($this->included === null) {
            $this->authored();
        }

        return $this->included === true;
    }

    /**
     * A definition of the result that is one of the handed view's, as an engine-node transform keeps it.
     */
    public function adopt(SnippetDefinition $definition): void
    {
        $this->authored()[$definition] = true;
    }

    /**
     * The view with each use spelled; a definition that is not an authored one among the blocks of the document or of
     * an expanded include is reported.
     */
    public function rewrite(Document $view): Document
    {
        $this->losses = [];
        $this->top = new WeakMap();
        $this->markTop($view->children);
        // Every list, the metadata and the fallbacks included, depth first as the engine pass walks them; the edit
        // enters each node itself, so the rewriter enters none.
        $this->rewriter = new ChildListRewriter($this->edit(...), enter: static fn (): bool => false);

        return $this->rewriter->document($view);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edit(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item instanceof SnippetUse) {
                $spelled = $this->spelled($item);
                $this->losses[] = $this->loss($spelled, $item->pos);
                $out[] = $spelled;

                continue;
            }
            if ($item instanceof SnippetDefinition) {
                if (!isset($this->top[$item]) || !$this->isAuthored($item)) {
                    $this->losses[] = $this->loss($item, $item->pos);
                }
                $out[] = $item;

                continue;
            }
            if ($item instanceof IncludeNode) {
                $this->markTop($item->children ?? []);
            }
            $out[] = $this->rewriter?->rewrite($item) ?? $item;
        }

        return $out;
    }

    /**
     * @param array<object> $blocks
     */
    private function markTop(array $blocks): void
    {
        foreach ($blocks as $block) {
            if ($block instanceof SnippetDefinition) {
                $this->top[$block] = true;
            }
        }
    }

    private function isAuthored(SnippetDefinition $definition): bool
    {
        $authored = $this->authored();

        return isset($authored[$definition]) || ($definition->pos !== null && isset($this->positions[$definition->pos]));
    }

    /**
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition, true>
     */
    private function authored(): WeakMap
    {
        if ($this->authored !== null) {
            return $this->authored;
        }
        $this->authored = new WeakMap();
        $authored = $this->authored;
        $this->included = false;
        $this->collect($authored, $this->handed->children, false);
        ViewRewrite::visit($this->handed, function (Node $node) use ($authored): void {
            if ($node instanceof IncludeNode) {
                $this->collect($authored, $node->children ?? [], true);
            }
        }, true);

        return $authored;
    }

    /**
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition, true> $authored
     * @param array<object> $blocks
     * @param bool $included
     */
    private function collect(WeakMap $authored, array $blocks, bool $included): void
    {
        foreach ($blocks as $block) {
            if (!$block instanceof SnippetDefinition) {
                continue;
            }
            $authored[$block] = true;
            if ($block->pos !== null) {
                $this->positions[$block->pos] = true;
            }
            $this->included = $this->included || $included;
        }
    }

    /**
     * C2-N-093: the use written as its source spelling, at its range.
     */
    private function spelled(SnippetUse $use): Text|Paragraph
    {
        $text = new Text(Syntax::spelling($use->name), pos: $use->pos);

        return $use->mode === SnippetMode::Block ? new Paragraph([$text], pos: $use->pos) : $text;
    }

    private function loss(Node $at, ?Position $pos): RenderLoss
    {
        return new RenderLoss(self::CODE, 'warning', Message::fill(self::CODE), $pos?->file, null, [], null, $at);
    }
}
