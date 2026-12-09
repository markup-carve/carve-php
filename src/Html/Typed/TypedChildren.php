<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Generated\Xref;

/**
 * The attributes and the child nodes of each node kind the readonly renderer writes, in the order RenderState walks
 * them (Walk::kids()): title, children, then caption and long descriptions.
 *
 * @internal
 */
trait TypedChildren
{
    /**
     * Set where extensions are registered: extension nodes are walked through their view (C2-X-032).
     */
    private ?TypedExtensionView $extensionView = null;

    /**
     * The attributes and the child nodes of a kind the readonly renderer writes; any other kind takes the engine path.
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function childrenOf(object $node): array
    {
        if ($node instanceof Text || $node instanceof SoftBreak) {
            return [$node->attrs, []];
        }
        if ($node instanceof Paragraph) {
            return [$node->attrs, $node->caption === null ? $node->children : [...$node->children, $node->caption]];
        }
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Link
            || $node instanceof Heading || $node instanceof ListNode || $node instanceof ListItem
            || $node instanceof TableHead || $node instanceof TableBody || $node instanceof TableFoot
            || $node instanceof TableRow || $node instanceof TableCell || $node instanceof CellParagraph
            || $node instanceof Footnote || $node instanceof InlineFootnote || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline || $node instanceof Span || $node instanceof SmallCaps
            || $node instanceof LineBlock || $node instanceof Line || $node instanceof Caption
            || $node instanceof DefinitionList || $node instanceof DefinitionTerm || $node instanceof DefinitionDescription
        ) {
            return [$node->attrs, $node->children];
        }
        if (
            $node instanceof Code || $node instanceof FootnoteRef
            || $node instanceof HardBreak || $node instanceof SmartPunctuation || $node instanceof Comment
            || $node instanceof ThematicBreak || $node instanceof LinkReferenceDefinition
            || $node instanceof TableColumn || $node instanceof RawBlock || $node instanceof RawInline
            || $node instanceof Frontmatter || $node instanceof Mention || $node instanceof Tag || $node instanceof Symbol
            || $node instanceof Autolink || $node instanceof Math
            || $node instanceof NonBreakingSpace || $node instanceof LiteralInline || $node instanceof CriticComment
            || $node instanceof CaptionNumber || $node instanceof Xref || $node instanceof Abbreviation || $node instanceof AbbreviationDef
        ) {
            return [$node->attrs, []];
        }

        return $this->captionedChildren($node);
    }

    /**
     * C2-X-032: the attributes and child nodes of a view node; an extension node no renderer claims is walked through
     * its fallback.
     *
     * @param object $node
     * @param bool $claimed An extension is registered, so an extension node may be claimed.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function viewChildrenOf(object $node, bool $claimed): array
    {
        if (($node instanceof BlockExtension || $node instanceof InlineExtension) && $this->extensionView !== null) {
            return $this->extensionChildren($node);
        }
        if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
            if ($claimed || $node->fallback === null) {
                throw new UnsupportedNode();
            }

            return [$node->attrs, $node->fallback];
        }

        return $this->childrenOf($node);
    }

    /**
     * The child nodes of the extension nodes no extension claims, which the HTML renderer writes and childrenOf() leaves
     * to the engine path (the text export reads them there): a leaf extension's label, an inline extension's content
     * and fallback. A walk asks for them only where childrenOf() refuses a node, so the common kinds pay no check.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode Any other kind.
     *
     * @return array<object>
     */
    private function extensionNodes(object $node, UnsupportedNode $refused): array
    {
        return match (true) {
            $node instanceof LeafExtension => $node->children,
            $node instanceof InlineExtension && $node->slots === null => [...$node->children, ...$node->fallback ?? []],
            default => throw $refused,
        };
    }

    /**
     * The kinds with a caption, a title or long descriptions besides their children; any other kind takes the engine
     * path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function captionedChildren(object $node): array
    {
        if ($node instanceof BlockQuote || $node instanceof FigureGroup || $node instanceof Table) {
            return [$node->attrs, $node->caption === null ? $node->children : [...$node->children, $node->caption]];
        }
        if ($node instanceof Image) {
            return [$node->attrs, $node->longDescription ?? []];
        }
        if ($node instanceof CodeBlock) {
            return [$node->attrs, $node->caption === null ? $node->title ?? [] : [...$node->title ?? [], $node->caption]];
        }
        if ($node instanceof Div || $node instanceof Admonition || $node instanceof Directive) {
            return [$node->attrs, array_merge($node->title ?? [], $node->children)];
        }
        if ($node instanceof IncludeNode) {
            return [$node->attrs, $node->children ?? ($node->caption === null ? [] : [$node->caption])];
        }
        if (
            $this->extensionView !== null
            && ($node instanceof BlockExtension || $node instanceof InlineExtension || $node instanceof LeafExtension)
        ) {
            return $this->extensionChildren($node);
        }

        throw new UnsupportedNode();
    }

    /**
     * `Walk::kids()` of an extension node where no extension is registered, so none is claimed: the fallback, the label
     * of a leaf, and the content and slots of a core inline extension.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode Any other kind.
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function unclaimedChildren(object $node, UnsupportedNode $refused): array
    {
        if (($node instanceof BlockExtension || $node instanceof InlineExtension) && $node->fallback !== null) {
            return [$node->attrs, $node->fallback];
        }
        if ($node instanceof LeafExtension || $node instanceof InlineExtension) {
            return $this->extensionChildren($node);
        }

        throw $refused;
    }

    /**
     * `Walk::kids()` of an extension node: the view of one with a fallback, the label of a leaf, and the content and
     * slots of a core inline extension.
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function extensionChildren(BlockExtension|InlineExtension|LeafExtension $node): array
    {
        if ($node instanceof LeafExtension) {
            return [$node->attrs, $node->children];
        }
        if ($node instanceof InlineExtension && $node->fallback === null) {
            $kids = $node->children;
            foreach ($node->slots->items ?? [] as $list) {
                array_push($kids, ...$list);
            }

            return [$node->attrs, $kids];
        }
        assert($this->extensionView !== null);

        return [$node->attrs, $this->extensionView->kids($node)];
    }
}
