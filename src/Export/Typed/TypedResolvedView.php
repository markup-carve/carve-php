<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Html\Typed\TypedResolution;
use MarkupCarve\Carve\Html\Typed\TypedViewResolver;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Options;

/**
 * Engine::resolvedTree() for an export of a readonly tree whose results it cannot take from a parse: the snippet uses
 * expanded (C2-N-091), the view resolved again with the export's options (C2-A-133, C2-A-188) and its results
 * written into the nodes, so the exports read them as they read those of a parse.
 *
 * @internal
 */
final class TypedResolvedView
{
    /**
     * The authored node a finding on each node of the view is located at.
     */
    public TypedStandIns $standIns;

    public readonly Document $document;

    private TypedResolution $resolution;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Options $o
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds|null $parsed The value a parse resolved the tree with.
     * @param bool $export Expand the snippet uses and resolve with the heading ids of the tree's parse, as an export
     *   does (C2-H-022, C2-H-131); the editor bridge keeps the authored uses and resolves with `$o` as given.
     */
    public function __construct(Document $doc, Options $o, ?HeadingIds $parsed = null, bool $export = true)
    {
        $this->standIns = new TypedStandIns();
        $view = $doc;
        if ($this->scan($doc) && $export) {
            $refs = new TypedMarkdownCopyRefs($doc, $o);
            $snippets = new TypedMarkdownSnippets($doc, $refs);
            $refs->targets = new TypedMarkdownTargets($snippets, $doc);
            $view = $snippets->expand($doc);
            $this->standIns = $snippets->standIns();
        }
        $resolve = $o;
        if ($export) {
            $resolve = clone $o;
            $ids = (new TypedExportHeadingIds($o->smartTypography ? $o->quotes : null))->of($doc, $parsed);
            $resolve->parseIds = $ids === null;
            $resolve->headingIds = $ids ?? $o->headingIds;
        }
        $this->resolution = (new TypedViewResolver($resolve, expandUses: $export))->resolve($view);
        $this->document = (new ChildListRewriter($this->resolvedList(...)))->document($view);
        if ($this->document !== $view && !$this->standIns->isEmpty()) {
            $this->carry($this->document, $view);
        }
    }

    /**
     * Whether the tree holds a snippet use.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode An expanded include, whose definitions resolve per file
     *   (C2-N-053), which the readonly resolver does not do.
     */
    private function scan(Document $doc): bool
    {
        $uses = false;
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof IncludeNode && $node->children !== null) {
                throw new UnsupportedNode();
            }
            $uses = $uses || $node instanceof SnippetUse;
        }

        return $uses;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function resolvedList(array $nodes, ChildSlot $slot): array
    {
        return array_map($this->resolved(...), $nodes);
    }

    /**
     * The node with the results the resolver gave it; the node itself where they are those it holds.
     */
    private function resolved(Node $node): Node
    {
        $resolution = $this->resolution;

        return match (true) {
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $this->note($node, $resolution->noteNumber($node)),
            $node instanceof Heading => $this->heading($node, $resolution->headingId($node)),
            $node instanceof Link => $this->link($node, $resolution),
            $node instanceof Image => $this->image($node, $resolution),
            default => $this->numbered($node, $resolution),
        };
    }

    private function note(FootnoteRef|InlineFootnote $node, ?int $number): FootnoteRef|InlineFootnote
    {
        return $node->number === $number ? $node : $node->withNumber($number);
    }

    private function heading(Heading $node, ?string $id): Heading
    {
        return $node->generatedId === $id ? $node : $node->withGeneratedId($id);
    }

    /**
     * Caption and equation numbers, cross-reference targets and abbreviation expansions.
     */
    private function numbered(Node $node, TypedResolution $resolution): Node
    {
        if ($node instanceof CaptionNumber) {
            $n = $resolution->captionNumber($node);

            return $node->n === $n ? $node : $node->withN($n);
        }
        if ($node instanceof Math) {
            $number = $resolution->equationNumber($node);

            return $node->number === $number ? $node : $node->withNumber($number);
        }
        if ($node instanceof Xref) {
            $href = $resolution->xrefHref($node);

            return $node->href === $href ? $node : $node->withHref($href);
        }
        if ($node instanceof Abbreviation) {
            $expansion = $resolution->expansion($node);

            return $node->expansion === $expansion ? $node : $node->withExpansion($expansion);
        }

        return $node;
    }

    private function link(Link $node, TypedResolution $resolution): Link
    {
        if (!$resolution->isReferenceUse($node)) {
            return $node;
        }
        $href = $resolution->destination($node);
        $tooltip = $resolution->tooltip($node);

        return $href === $node->href && $tooltip === $node->tooltip ? $node : $node->withHref($href)->withTooltip($tooltip);
    }

    private function image(Image $node, TypedResolution $resolution): Image
    {
        if (!$resolution->isReferenceUse($node)) {
            return $node;
        }
        $src = $resolution->destination($node);
        $tooltip = $resolution->tooltip($node);

        return $src === $node->src && $tooltip === $node->tooltip ? $node : $node->withSrc($src)->withTooltip($tooltip);
    }

    /**
     * The nodes the results replaced keep the authored node a finding on them is located at; both trees have one shape.
     */
    private function carry(Node $resolved, Node $view): void
    {
        $walker = new NodeWalker($view);
        $stack = [[$resolved, $view]];
        while ($stack !== []) {
            [$r, $v] = array_pop($stack);
            if ($r === $v) {
                continue;
            }
            $this->standIns->carry($v, $r);
            $kids = $walker->children($r);
            foreach ($walker->children($v) as $at => $child) {
                $stack[] = [$kids[$at], $child];
            }
        }
    }
}
