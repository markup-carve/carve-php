<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Html\Typed\TypedDegrade;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * C2-H-219, C2-H-165: a tree with the blocks its profile degrades replaced by the paragraphs the render writes, so a
 * diff compares the blocks the render writes. A task item keeps the name read from its authored blocks.
 *
 * @internal
 */
final class DiffProfileBlocks
{
    private TypedDegrade $degrade;

    /**
     * The rebuilt note definitions, by the object id of the authored one.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private array $notes = [];

    public function __construct(private readonly TypedHtmlRenderer $renderer)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffView $view
     * @param bool $strict C2-H-130: a loss under `strictLosses` throws, as `render()` of the after tree does.
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function of(TypedDiffView $view, bool $strict): Document
    {
        $doc = $view->document;
        if ($this->renderer->o->profile === RenderProfile::Full) {
            return $doc;
        }
        $out = $this->renderer->renderLogged($doc, $view->includes, resolution: $view->resolution)
            ?? throw new UnsupportedNode();
        if ($strict && $this->renderer->o->strictLosses && $out->losses !== []) {
            throw new CarveRenderError();
        }
        $degrade = $this->renderer->degrade;
        if ($degrade === null) {
            return $doc;
        }
        $this->degrade = $degrade;
        $children = $this->blocks($doc->children);
        $view->resolution->replaceNotes($this->notes);

        return $children === null ? $doc : $doc->withChildren($children);
    }

    /**
     * The blocks with each degraded one replaced, or null when none changed.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>|null
     */
    private function blocks(array $blocks): ?array
    {
        $out = [];
        $changed = false;
        foreach ($blocks as $block) {
            $degraded = $this->degrade->degrades($block) ? $this->degrade->nodes($block) : null;
            if ($degraded !== null) {
                array_push($out, ...$degraded);
                $changed = true;

                continue;
            }
            $kept = $this->container($block);
            $changed = $changed || $kept !== $block;
            $out[] = $kept;
        }

        return $changed ? $out : null;
    }

    private function container(BlockContent $node): BlockContent
    {
        $kept = $this->rebuilt($node);
        if ($node instanceof Footnote && $kept instanceof Footnote) {
            $this->notes[spl_object_id($node)] = $kept;
        }

        return $kept;
    }

    private function rebuilt(BlockContent $node): BlockContent
    {
        if ($node instanceof ListNode || $node instanceof DefinitionList) {
            $items = [];
            $changed = false;
            foreach ($node->children as $item) {
                $kept = $item instanceof ListItem || $item instanceof DefinitionDescription ? $this->item($item) : $item;
                $changed = $changed || $kept !== $item;
                $items[] = $kept;
            }

            return $changed ? $node->withChildren($items) : $node;
        }
        if (
            $node instanceof BlockQuote || $node instanceof Div || $node instanceof Admonition || $node instanceof Directive
            || $node instanceof Footnote
        ) {
            $children = $this->blocks($node->children);

            return $children === null ? $node : $node->withChildren($children);
        }

        return $node;
    }

    private function item(ListItem|DefinitionDescription $item): ListItem|DefinitionDescription
    {
        $children = $this->blocks($item->children);
        if ($children === null) {
            return $item;
        }
        $next = $item->withChildren($children);
        $label = $item instanceof ListItem ? $this->renderer->taskLabels->written($item) : null;
        if ($label !== null) {
            $this->renderer->taskLabels->give($next, $label);
        }

        return $next;
    }
}
