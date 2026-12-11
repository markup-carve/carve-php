<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;

/**
 * The attributes and the child nodes of each node kind the readonly renderer writes, in the order RenderState walks
 * them (Walk::kids()): title, children, then caption and long descriptions.
 *
 * @internal
 */
trait TypedChildren
{
    /**
     * The kinds whose child nodes are their children and nothing else.
     *
     * @var array<string, true>
     */
    private const CHILD_KINDS = [
        Emphasis::class => true,
        Strong::class => true,
        Link::class => true,
        Heading::class => true,
        ListNode::class => true,
        ListItem::class => true,
        TableHead::class => true,
        TableBody::class => true,
        TableFoot::class => true,
        TableRow::class => true,
        TableCell::class => true,
        CellParagraph::class => true,
        Footnote::class => true,
        InlineFootnote::class => true,
        Delete::class => true,
        Insert::class => true,
        Highlight::class => true,
        Strike::class => true,
        Subscript::class => true,
        Superscript::class => true,
        Underline::class => true,
        Span::class => true,
        SmallCaps::class => true,
        LineBlock::class => true,
        Line::class => true,
        Caption::class => true,
        DefinitionList::class => true,
        DefinitionTerm::class => true,
        DefinitionDescription::class => true,
    ];

    /**
     * The kinds without child nodes.
     *
     * @var array<string, true>
     */
    private const LEAF_KINDS = [
        Text::class => true,
        SoftBreak::class => true,
        Code::class => true,
        FootnoteRef::class => true,
        HardBreak::class => true,
        SmartPunctuation::class => true,
        Comment::class => true,
        ThematicBreak::class => true,
        LinkReferenceDefinition::class => true,
        TableColumn::class => true,
        RawBlock::class => true,
        RawInline::class => true,
        Frontmatter::class => true,
        Mention::class => true,
        Tag::class => true,
        Symbol::class => true,
        Autolink::class => true,
        Math::class => true,
        NonBreakingSpace::class => true,
        LiteralInline::class => true,
        CriticComment::class => true,
        CaptionNumber::class => true,
        Xref::class => true,
        Abbreviation::class => true,
        AbbreviationDef::class => true,
    ];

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
        // Every node class is final, so its name stands for an instanceof check; a failed instanceof against a node
        // class costs about as much as this lookup, and the chain ran up to 55 of them per visited node.
        $class = $node::class;
        if (isset(self::CHILD_KINDS[$class])) {
            return [$node->attrs, $node->children];
        }
        if (isset(self::LEAF_KINDS[$class])) {
            return [$node->attrs, []];
        }
        if ($node instanceof Paragraph) {
            return [$node->attrs, $node->caption === null ? $node->children : [...$node->children, $node->caption]];
        }

        return $this->captionedChildren($node);
    }

    /**
     * C2-X-032: the attributes and child nodes of a view node; an extension node no renderer claims is walked through
     * its fallback, its label or its content and slots.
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
        $extension = $node instanceof BlockExtension || $node instanceof InlineExtension || $node instanceof LeafExtension;
        if ($extension && $this->extensionView !== null) {
            return $this->extensionChildren($node);
        }
        if ($extension && $claimed) {
            throw new UnsupportedNode();
        }

        return $extension ? $this->unclaimedChildren($node, new UnsupportedNode()) : $this->childrenOf($node);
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
