<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownCarrierLines;
use Throwable;

/**
 * The `roundtrip` carrier comments of the readonly Markdown export (Markdown::carrierMarkers()): the canonical source
 * of a container without its body, written from a readonly document that holds only that container.
 *
 * @internal
 */
final class TypedMarkdownCarriers
{
    /**
     * The number of carried fences around the block being written.
     */
    public int $depth = 0;

    /**
     * The carried admonitions around the block being written; the GFM importer pairs admonitions only.
     */
    public int $admonitionDepth = 0;

    private MarkdownCarrierLines $lines;

    public function __construct(private bool $roundtrip)
    {
        $this->lines = new MarkdownCarrierLines();
    }

    /**
     * The comments before and after a container, or null where it is not carried.
     *
     * @return array{string, string}|null
     */
    public function markers(Admonition|Directive|Div|LineBlock|FigureGroup $node): ?array
    {
        // An inner unsupported pair would invalidate the outer admonition pair.
        if (!$this->roundtrip || ($this->admonitionDepth > 0 && !$node instanceof Admonition)) {
            return null;
        }
        try {
            $source = Carve::write(new Document([$node->withChildren([])], AstVersion::CURRENT));
        } catch (Throwable) {
            return null;
        }

        return $this->lines->markers($source, $this->depth);
    }
}
