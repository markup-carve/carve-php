<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;

/**
 * The results the resolve stage writes into a node (C2-A-133): note and caption numbers, heading ids, the targets of
 * reference links, images and cross-references, and table column results.
 *
 * @internal
 */
final readonly class ResolveResults
{
    /**
     * @param bool $columns Clear table column results too; a resolve that does not derive them keeps them.
     */
    public function __construct(private bool $columns = true)
    {
    }

    /**
     * A node the resolve would write to: one the transform built carries no result of it yet.
     */
    public function pending(Node $node): bool
    {
        return match (true) {
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $node->number === null,
            $node instanceof Heading => $node->generatedId === null,
            $node instanceof CaptionNumber => $node->n === null,
            $node instanceof Math => $node->numberPrefix !== null && $node->number === null,
            $node instanceof Link => $node->key !== null && $node->namespace === 'link' && $node->href === null,
            $node instanceof Image => $node->key !== null && $node->namespace === 'link' && $node->src === null,
            $node instanceof Xref => $node->href === null,
            default => false,
        };
    }

    public function cleared(Node $node): Node
    {
        return match (true) {
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $node->number === null ? $node : $node->withNumber(null),
            $node instanceof Heading => $node->generatedId === null ? $node : $node->withGeneratedId(null),
            $node instanceof CaptionNumber => $node->n === null ? $node : $node->withN(null),
            $node instanceof Math => $node->numberPrefix === null || $node->number === null ? $node : $node->withNumber(null),
            default => $this->unreferenced($node),
        };
    }

    /**
     * The targets of reference links and images, cross-references and table columns.
     */
    private function unreferenced(Node $node): Node
    {
        return match (true) {
            $node instanceof Link => $node->key === null || $node->namespace !== 'link' ? $node : $node->withHref(null)->withTooltip(null),
            $node instanceof Image => $node->key === null || $node->namespace !== 'link' ? $node : $node->withSrc(null)->withTooltip(null),
            $node instanceof Xref => $node->href === null ? $node : $node->withHref(null),
            $node instanceof TableColumn => !$this->columns || $node->resolvedAlign === null && $node->resolvedValign === null
                ? $node
                : $node->withResolvedAlign(null)->withResolvedValign(null),
            default => $node,
        };
    }
}
