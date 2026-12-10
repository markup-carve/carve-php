<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Underline;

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
