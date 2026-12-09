<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Html\Typed\TypedDegrade;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * C2-H-219, C2-H-165: a tree with the blocks its profile degrades replaced by the paragraphs the render writes, so a
 * diff compares the blocks the render writes. A task item keeps the name read from its authored blocks.
 *
 * @internal
 */
final class DiffProfileBlocks
{
    private TypedDegrade $degrade;

    public function __construct(private readonly TypedHtmlRenderer $renderer)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param bool $strict C2-H-130: a loss under `strictLosses` throws, as `render()` of the after tree does.
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function of(Document $doc, bool $strict): Document
    {
        if ($this->renderer->o->profile === RenderProfile::Full) {
            return $doc;
        }
        $out = $this->renderer->renderLogged($doc, false) ?? throw new UnsupportedNode();
        if ($strict && $this->renderer->o->strictLosses && $out->losses !== []) {
            throw new CarveRenderError();
        }
        $degrade = $this->renderer->degrade;
        if ($degrade === null) {
            return $doc;
        }
        $this->degrade = $degrade;
        $children = $this->blocks($doc->children);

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
        if ($label !== null && $next instanceof ListItem) {
            $this->renderer->taskLabels->give($next, $label);
        }

        return $next;
    }
}
