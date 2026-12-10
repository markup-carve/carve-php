<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Generator;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Resolve\ResolveResults;

/**
 * Writes the results of a TypedResolution into the nodes of the view it resolved, as the engine's resolve stage
 * writes them (C2-A-133); a node whose results are those it holds stays the same object.
 *
 * @internal
 */
final class TypedResultWriter
{
    /**
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution $resolution
     * @param \MarkupCarve\Carve\Resolve\ResolveResults|null $unvisited Clears the results of a node the resolve did not
     *   visit; null keeps them as the tree holds them.
     */
    public function __construct(private readonly TypedResolution $resolution, private readonly ?ResolveResults $unvisited = null)
    {
    }

    public function document(Document $view): Document
    {
        return (new ChildListRewriter($this->resolvedList(...)))->document($view);
    }

    /**
     * Each node of `$view` that `$resolved`, the written document, holds as another object, with that object; both
     * trees have one shape.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    public function replaced(Node $resolved, Node $view): Generator
    {
        $walker = new NodeWalker($view);
        $stack = [[$resolved, $view]];
        while ($stack !== []) {
            [$r, $v] = array_pop($stack);
            if ($r === $v) {
                continue;
            }

            yield $v => $r;

            $kids = $walker->children($r);
            foreach ($walker->children($v) as $at => $child) {
                $stack[] = [$kids[$at], $child];
            }
        }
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

    private function resolved(Node $node): Node
    {
        $resolution = $this->resolution;
        if (!$resolution->visited($node)) {
            return $this->unvisited?->cleared($node) ?? $node;
        }

        return match (true) {
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $this->note($node, $resolution->noteNumber($node)),
            $node instanceof Heading => $this->heading($node, $resolution->headingId($node)),
            $node instanceof Link => $this->link($node),
            $node instanceof Image => $this->image($node),
            default => $this->numbered($node),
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
    private function numbered(Node $node): Node
    {
        $resolution = $this->resolution;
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

    private function link(Link $node): Link
    {
        $resolution = $this->resolution;
        if (!$resolution->isReferenceUse($node)) {
            return $node;
        }
        $href = $resolution->destination($node);
        $tooltip = $resolution->tooltip($node);

        return $href === $node->href && $tooltip === $node->tooltip ? $node : $node->withHref($href)->withTooltip($tooltip);
    }

    private function image(Image $node): Image
    {
        $resolution = $this->resolution;
        if (!$resolution->isReferenceUse($node)) {
            return $node;
        }
        $src = $resolution->destination($node);
        $tooltip = $resolution->tooltip($node);

        return $src === $node->src && $tooltip === $node->tooltip ? $node : $node->withSrc($src)->withTooltip($tooltip);
    }
}
