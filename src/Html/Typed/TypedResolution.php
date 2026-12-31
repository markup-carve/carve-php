<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Xref;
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
     * The notes of a view resolved again, note 1 at index 0.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\InlineFootnote>
     */
    public array $notes = [];

    /**
     * Whether the references outside the walked view of the extension nodes are resolved too.
     */
    public bool $bothViews = false;

    /**
     * The destinations of references resolved against the headings of the expanded view (TypedHeadingIds), false for
     * one that no heading resolves; they stand before the results the parse wrote into the nodes.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string|false>|null
     */
    public ?WeakMap $headingReferences = null;

    /**
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, int|string|\MarkupCarve\Carve\Html\Typed\TypedReference>|null $results
     *   The results of a changed view; null reads those the parse wrote into the nodes.
     * @param bool $parseIds The `parseIds` option keeps the parse's heading ids.
     * @param \WeakMap<object, true>|null $visited The nodes the resolver walked; null for all.
     * @param \MarkupCarve\Carve\Html\Typed\TypedExtensionView|null $extensionView The view the resolver walked an
     *   extension node through; null walks every extension node through its fallback.
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Html\Typed\TypedReference>|null $references
     *   What the references of a written() view resolved to.
     */
    public function __construct(
        private readonly ?WeakMap $results = null,
        private readonly bool $parseIds = false,
        private readonly ?WeakMap $visited = null,
        private readonly ?TypedExtensionView $extensionView = null,
        private readonly ?WeakMap $references = null,
    ) {
    }

    /**
     * The resolution of the view TypedResultWriter wrote: its nodes hold their results, but not the definitions these
     * came from.
     *
     * @param iterable<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node> $replaced Each node of this view that the
     *   written one holds as another object, with that object.
     */
    public function written(iterable $replaced): self
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Html\Typed\TypedReference> $references */
        $references = new WeakMap();
        foreach ($this->results ?? [] as $node => $result) {
            if ($result instanceof TypedReference) {
                $references[$node] = $result;
            }
        }
        $numbers = [];
        foreach ($this->notes as $at => $note) {
            $numbers[spl_object_id($note)] = $at;
        }
        $notes = $this->notes;
        foreach ($replaced as $from => $to) {
            if (isset($references[$from])) {
                $references[$to] = $references[$from];
            }
            $at = $numbers[spl_object_id($from)] ?? null;
            if ($at !== null && ($to instanceof Footnote || $to instanceof InlineFootnote)) {
                $notes[$at] = $to;
            }
        }
        $written = new self(references: $references);
        $written->notes = $notes;

        return $written;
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
        if ($this->visited === null || $this->bothViews || $node->fallback === null) {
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
        if ($this->references !== null && isset($this->references[$original])) {
            $this->references[$copy] = $this->references[$original];
        }
        if ($this->headingReferences !== null && isset($this->headingReferences[$original])) {
            $this->headingReferences[$copy] = $this->headingReferences[$original];
        }
        if ($this->visited !== null && isset($this->visited[$original])) {
            $this->visited[$copy] = true;
        }
    }

    public function noteNumber(FootnoteRef|InlineFootnote $mark): ?int
    {
        return $this->held($mark) ? $mark->number : $this->int($mark);
    }

    /**
     * The definition a mark resolved to, in the file the resolver looked it up in (C2-N-092); null where the render
     * looks it up itself.
     */
    public function footnote(FootnoteRef $mark): ?Footnote
    {
        // On a changed view the number a node holds counts in the tree it came from.
        $number = $this->results !== null && $this->held($mark) ? null : $this->noteNumber($mark);
        $note = $number === null ? null : $this->notes[$number - 1] ?? null;

        return $note instanceof Footnote ? $note : null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\InlineFootnote> $rebuilt The
     *   nodes written in place of notes, by the object id of the note.
     */
    public function replaceNotes(array $rebuilt): void
    {
        foreach ($rebuilt === [] ? [] : $this->notes as $at => $note) {
            $this->notes[$at] = $rebuilt[spl_object_id($note)] ?? $note;
        }
    }

    /**
     * Whether `definition()` knows what the reference resolved to, a definition or none; else the render looks it up.
     */
    public function resolvesDefinition(Link|Image $node): bool
    {
        return $this->results === null
            ? isset($this->references[$node]) : !$this->held($node) && $this->isReferenceUse($node);
    }

    public function definition(Link|Image $node): ?LinkReferenceDefinition
    {
        $reference = $this->results === null ? $this->references[$node] ?? null : $this->reference($node);

        return $reference?->definition;
    }

    public function headingId(Heading $heading): ?string
    {
        if ($this->held($heading)) {
            return $heading->generatedId;
        }

        return ($this->parseIds ? $heading->generatedId : null) ?? $this->string($heading);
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
        if ($this->headingReferences !== null && isset($this->headingReferences[$node])) {
            $destination = $this->headingReferences[$node];

            return $destination === false ? null : $destination;
        }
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
