<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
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
     *   Null reads the parse's results.
     * @param bool $parseIds The `parseIds` option keeps the parse's heading ids.
     */
    private function __construct(private readonly ?WeakMap $results, private readonly bool $parseIds = false)
    {
    }

    /**
     * The results the parse wrote into the nodes.
     */
    public static function ofParse(): self
    {
        return new self(null);
    }

    /**
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, int|string|\MarkupCarve\Carve\Html\Typed\TypedReference> $results
     * @param bool $parseIds
     */
    public static function ofView(WeakMap $results, bool $parseIds): self
    {
        return new self($results, $parseIds);
    }

    public function changed(): bool
    {
        return $this->results !== null;
    }

    /**
     * A copy the render writes in place of a node keeps the node's results.
     */
    public function standIn(Node $copy, Node $original): void
    {
        if ($this->results !== null && isset($this->results[$original])) {
            $this->results[$copy] = $this->results[$original];
        }
    }

    public function noteNumber(FootnoteRef|InlineFootnote $mark): ?int
    {
        return $this->results === null ? $mark->number : $this->int($mark);
    }

    public function headingId(Heading $heading): ?string
    {
        return $this->results === null || $this->parseIds ? $heading->generatedId : $this->string($heading);
    }

    public function captionNumber(CaptionNumber $mark): ?int
    {
        return $this->results === null ? $mark->n : $this->int($mark);
    }

    public function equationNumber(Math $math): ?int
    {
        return $this->results === null || $math->numberPrefix === null ? $math->number : $this->int($math);
    }

    public function xrefHref(Xref $xref): ?string
    {
        return $this->results === null ? $xref->href : $this->string($xref);
    }

    public function expansion(Abbreviation $abbreviation): ?string
    {
        return $this->results === null ? $abbreviation->expansion : $this->string($abbreviation);
    }

    /**
     * The destination of a link, or the source of an image; a reference use takes its definition's (C2-I-081).
     */
    public function destination(Link|Image $node): ?string
    {
        $own = $node instanceof Link ? $node->href : $node->src;
        if ($this->results === null || !TypedReference::isUse($node)) {
            return $own;
        }

        return $this->reference($node)?->destination;
    }

    /**
     * C2-A-115, C2-A-135: the tooltip of a reference use is a result, copied from its definition.
     */
    public function tooltip(Link|Image $node): ?string
    {
        if ($this->results === null || !TypedReference::isUse($node)) {
            return $node->tooltip;
        }

        return $this->reference($node)?->tooltip;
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
