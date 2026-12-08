<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;

/**
 * One paired inline content, still on the scanner's builders, waiting for resolution before it closes.
 *
 * @internal
 */
final readonly class TypedContent
{
    /**
     * @param list<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $owner The block whose content or caption this is.
     * @param bool $caption Whether this is the owner's caption.
     * @param list<\MarkupCarve\Carve\Node> $notes Footnote references and inline footnotes outside any inline
     *     footnote, in document order.
     * @param list<\MarkupCarve\Carve\Node> $maths Math nodes with a number prefix, in document order.
     * @param list<\MarkupCarve\Carve\Node> $refs Keyed links, images, cross-references and abbreviations, in
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions|null $scope
     *     document order.
     */
    public function __construct(
        public array $nodes,
        public TypedFrameBuilder $owner,
        public bool $caption = false,
        public array $notes = [],
        public array $maths = [],
        public array $refs = [],
        public ?TypedDefinitions $scope = null,
    ) {
    }

    public function heading(): ?TypedFrameBuilder
    {
        return $this->owner->kind === Frame::HEADING && !$this->caption ? $this->owner : null;
    }
}
