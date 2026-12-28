<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\Xref;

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

    /**
     * `$node` with the results of `$resolved`, a node of the same kind and content.
     */
    public function taken(Node $node, Node $resolved): Node
    {
        return match (true) {
            $node instanceof FootnoteRef && $resolved instanceof FootnoteRef,
            $node instanceof InlineFootnote && $resolved instanceof InlineFootnote,
            $node instanceof Math && $resolved instanceof Math => $node->withNumber($resolved->number),
            $node instanceof Heading && $resolved instanceof Heading => $node->withGeneratedId($resolved->generatedId),
            $node instanceof CaptionNumber && $resolved instanceof CaptionNumber => $node->withN($resolved->n),
            $node instanceof Link && $resolved instanceof Link
                => $node->withHref($resolved->href)->withTooltip($resolved->tooltip),
            $node instanceof Image && $resolved instanceof Image => $node->withSrc($resolved->src)->withTooltip($resolved->tooltip),
            $node instanceof Xref && $resolved instanceof Xref => $node->withHref($resolved->href),
            $node instanceof Abbreviation && $resolved instanceof Abbreviation => $node->withExpansion($resolved->expansion),
            default => $node,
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
