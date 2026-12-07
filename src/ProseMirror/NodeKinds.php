<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CitationDefinition;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Section;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;

/**
 * The groups of readonly node classes the renderer loads alike.
 *
 * @internal
 */
final class NodeKinds
{
    public function textblockOf(
        Node|BlockContent|InlineContent $node,
    ): Paragraph|Heading|DefinitionTerm|Line|CitationDefinition|null {
        return $node instanceof Paragraph || $node instanceof Heading || $node instanceof DefinitionTerm
            || $node instanceof Line || $node instanceof CitationDefinition ? $node : null;
    }

    public function captionOf(Node|BlockContent|InlineContent $node): ?Caption
    {
        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote
            || $node instanceof Table || $node instanceof FigureGroup || $node instanceof IncludeNode ? $node->caption : null;
    }

    public function container(
        Node|BlockContent|InlineContent $node,
    ): BlockQuote|Div|Admonition|Directive|Section|FigureGroup|BlockExtension|Footnote|DefinitionDescription|Caption|null {
        return $node instanceof BlockQuote || $node instanceof Div || $node instanceof Admonition || $node instanceof Directive
            || $node instanceof Section || $node instanceof FigureGroup || $node instanceof BlockExtension
            || $node instanceof Footnote || $node instanceof DefinitionDescription || $node instanceof Caption ? $node : null;
    }

    /**
     * The children of an inline container, or `[]`.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function inner(Node|BlockContent|InlineContent $node): array
    {
        return $node instanceof Strong || $node instanceof Emphasis || $node instanceof Underline || $node instanceof Strike
            || $node instanceof Highlight || $node instanceof Subscript || $node instanceof Superscript
            || $node instanceof Insert || $node instanceof Delete || $node instanceof SmallCaps || $node instanceof Span
            || $node instanceof Link || $node instanceof InlineFootnote || $node instanceof InlineExtension
            || $node instanceof CitationGroup ? $node->children : [];
    }
}
