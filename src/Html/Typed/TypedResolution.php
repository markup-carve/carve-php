<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use WeakMap;

/**
 * The resolve results one render reads: those the parse wrote into the nodes, or, for a view a document transform
 * changed, those `TypedViewResolver` derived again. A result the resolver did not give is unresolved, as the engine
 * clears every result before it resolves a tree again (C2-A-133).
 *
 * @internal
 */
final class TypedResolution
{
    /**
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, int|string|\MarkupCarve\Carve\Html\Typed\TypedReference>|null $results
     *   The results of a changed view; null reads those the parse wrote into the nodes.
     * @param bool $parseIds The `parseIds` option keeps the parse's heading ids.
     * @param \WeakMap<object, true>|null $visited The nodes the resolver walked; null for all.
     * @param \MarkupCarve\Carve\Html\Typed\TypedExtensionView|null $extensionView The view the resolver walked an
     *   extension node through; null walks every extension node through its fallback.
     */
    public function __construct(
        private readonly ?WeakMap $results = null,
        private readonly bool $parseIds = false,
        private readonly ?WeakMap $visited = null,
        private readonly ?TypedExtensionView $extensionView = null,
    ) {
    }

    /**
     * Whether the resolve visited `$node`. The engine resolves the one view of an extension node it walks (C2-X-032)
     * and leaves the results of the other as the tree holds them.
     */
    public function visited(Node $node): bool
    {
        return $this->visited === null || isset($this->visited[$node]);
    }

    /**
     * C2-X-032: the lists of an extension node the resolve did not walk, which keep the results the tree holds. A parse
     * may share a node between a slot and the fallback, so a walked copy must not write into the other view.
     *
     * @return list<\MarkupCarve\Carve\Ast\ChildSlot>
     */
    public function unwalked(BlockExtension|InlineExtension $node): array
    {
        if ($this->visited === null || $node->fallback === null) {
            return [];
        }

        return $this->extensionView?->unwalked($node) ?? [ChildSlot::Children, ChildSlot::Slots];
    }

    public function changed(): bool
    {
        return $this->results !== null;
    }

    /**
     * A copy the render writes in place of a node keeps the node's results, and whether the resolve visited it.
     */
    public function standIn(Node $copy, Node $original): void
    {
        if ($this->results !== null && isset($this->results[$original])) {
            $this->results[$copy] = $this->results[$original];
        }
        if ($this->visited !== null && isset($this->visited[$original])) {
            $this->visited[$copy] = true;
        }
    }

    public function noteNumber(FootnoteRef|InlineFootnote $mark): ?int
    {
        return $this->held($mark) ? $mark->number : $this->int($mark);
    }

    public function headingId(Heading $heading): ?string
    {
        return $this->held($heading) || $this->parseIds ? $heading->generatedId : $this->string($heading);
    }

    public function captionNumber(CaptionNumber $mark): ?int
    {
        return $this->held($mark) ? $mark->n : $this->int($mark);
    }

    public function equationNumber(Math $math): ?int
    {
        return $this->held($math) || $math->numberPrefix === null ? $math->number : $this->int($math);
    }

    public function xrefHref(Xref $xref): ?string
    {
        return $this->held($xref) ? $xref->href : $this->string($xref);
    }

    public function expansion(Abbreviation $abbreviation): ?string
    {
        return $this->held($abbreviation) ? $abbreviation->expansion : $this->string($abbreviation);
    }

    /**
     * The destination of a link, or the source of an image; a reference use takes its definition's (C2-I-081).
     */
    public function destination(Link|Image $node): ?string
    {
        $own = $node instanceof Link ? $node->href : $node->src;
        if ($this->held($node) || !$this->isReferenceUse($node)) {
            return $own;
        }

        return $this->reference($node)?->destination;
    }

    /**
     * C2-A-115, C2-A-135: the tooltip of a reference use is a result, copied from its definition.
     */
    public function tooltip(Link|Image $node): ?string
    {
        if ($this->held($node) || !$this->isReferenceUse($node)) {
            return $node->tooltip;
        }

        return $this->reference($node)?->tooltip;
    }

    /**
     * A use the resolve stage resolves: a keyed link or image in the link namespace.
     */
    public function isReferenceUse(Link|Image $node): bool
    {
        return $node->key !== null && $node->namespace === TypedReference::NAMESPACE;
    }

    /**
     * Whether the render reads the result the node holds: every result of a parse, and on a changed view those of a
     * node in the extension view the resolve did not visit (C2-X-032), which keeps them as the tree holds them.
     */
    private function held(Node $node): bool
    {
        return $this->results === null || !$this->visited($node);
    }

    private function reference(Link|Image $node): ?TypedReference
    {
        $result = $this->results[$node] ?? null;

        return $result instanceof TypedReference ? $result : null;
    }

    private function int(Node $node): ?int
    {
        $result = $this->results[$node] ?? null;

        return is_int($result) ? $result : null;
    }

    private function string(Node $node): ?string
    {
        $result = $this->results[$node] ?? null;

        return is_string($result) ? $result : null;
    }
}
