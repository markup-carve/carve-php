<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\TaskMark;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListItemTask;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Include\TypedExpansion;
use MarkupCarve\Carve\Inline\InlineSyntax;
use function array_slice;
use function count;

/**
 * Children accumulated while a block frame is open. The public node is made at close.
 *
 * @internal
 */
final class TypedFrameBuilder
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    public array $children = [];

    /**
     * Source start of each child, parallel to `$children` while the block is open.
     *
     * @var list<int>
     */
    private array $starts = [];

    public ?Frame $caption = null;

    /**
     * The blocks an include directive expanded to (C2-N-001).
     */
    public ?TypedExpansion $expansion = null;

    /**
     * The factory of the included file this subtree was parsed from; null keeps the enclosing one.
     */
    public ?TypedLeafFactory $leaves = null;

    public ?string $generatedId = null;

    /**
     * The scanner's builders of this block's own inline content, once resolution has paired them; plain texts and
     * breaks are readonly already.
     *
     * @var array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public ?array $paired = null;

    /**
     * This block's own content, already readonly: a single run of plain text (`TypedInlineFactory::plainText()`).
     *
     * @var list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public ?array $frozen = null;

    /**
     * Whether this block holds inline content as its children.
     */
    public readonly bool $inline;

    public readonly int $kind;

    /**
     * The parser frame; null once a released block has made its head.
     */
    private ?Frame $frame;

    /**
     * Whether the block closed without needing its frame again: its node is made from the facts below. Such a block
     * has no authored id, caption, title or include expansion.
     */
    public bool $released = false;

    private ?Attributes $releasedAttrs = null;

    private ?Position $releasedPos = null;

    private ?string $releasedLang = null;

    private ListNodeMarkerOrdered|ListNodeMarkerBullet|null $releasedMarker = null;

    private ?ListItemTask $releasedTask = null;

    private bool $releasedLoose = false;

    /**
     * The spans of a released block's inline content.
     *
     * @var array<int>
     */
    private array $spans = [];

    /**
     * @var array<int, true>
     */
    public const INLINE_KINDS = [
        Frame::PARAGRAPH => true,
        Frame::ATTR_PARAGRAPH => true,
        Frame::HEADING => true,
        Frame::TERM => true,
        Frame::SNIPPET_DEF => true,
        Frame::LEAF_EXTENSION => true,
    ];

    /**
     * Kinds whose node needs nothing from the frame but the facts known at close.
     *
     * @var array<int, true>
     */
    private const RELEASED = [
        Frame::PARAGRAPH => true,
        Frame::TERM => true,
        Frame::LIST => true,
        Frame::ITEM => true,
        Frame::QUOTE => true,
        Frame::DESC => true,
        Frame::DLIST => true,
    ];

    /**
     * A node a claim transform may be handed (`ClaimScope`): its subtree closes with positions.
     */
    public bool $claimable = false;

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param bool $hardBreaks
     * @param bool $leaf A leaf whose node is made when the document closes, after its definitions are known.
     * @param \MarkupCarve\Carve\Ast\Node|null $closed A leaf already closed before a caption attached to it.
     */
    public function __construct(
        Frame $frame,
        public bool $hardBreaks = false,
        public bool $leaf = false,
        public ?Node $closed = null,
    ) {
        $this->frame = $frame;
        $this->kind = $frame->kind;
        $this->inline = isset(self::INLINE_KINDS[$frame->kind]);
    }

    /**
     * @throws \LogicException
     */
    public function frame(): Frame
    {
        return $this->frame ?? throw new LogicException('The frame of a released block is gone');
    }

    /**
     * Released blocks never carry an authored id.
     */
    public function authoredId(): ?string
    {
        return $this->frame?->attrs?->id;
    }

    /**
     * @return array<int>
     */
    public function spans(): array
    {
        return $this->frame->spans ?? $this->spans;
    }

    public function nodeType(): ?NodeType
    {
        if ($this->released) {
            return match ($this->kind) {
                Frame::TERM => NodeType::DefinitionTerm,
                Frame::LIST => NodeType::ListNode,
                Frame::ITEM => NodeType::ListItem,
                Frame::DESC => NodeType::DefinitionDescription,
                Frame::DLIST => NodeType::DefinitionList,
                Frame::QUOTE => NodeType::BlockQuote,
                default => NodeType::Paragraph,
            };
        }

        return match ($this->kind) {
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH => NodeType::Paragraph,
            Frame::CODE => NodeType::CodeBlock,
            Frame::QUOTE => NodeType::BlockQuote,
            Frame::TABLE => NodeType::Table,
            default => NodeType::tryFrom($this->frame()->node),
        };
    }

    /**
     * A closed block keeps the facts of its node and lets the parser frame go, unless findings, ids or a role read it
     * later. The node itself is made once, with its children, in `toNode()`.
     */
    public function close(TypedLeafFactory $leaves): void
    {
        $frame = $this->frame;
        $this->starts = [];
        if (
            $frame === null || !isset(self::RELEASED[$frame->kind]) || $frame->attrs?->id !== null
            || $frame->findings !== [] || $frame->role !== null
        ) {
            return;
        }
        if ($frame->kind === Frame::LIST) {
            // Before the attributes: a `start` the marker takes leaves them.
            $this->releasedMarker = $leaves->listMarker($frame);
            $this->releasedLoose = $frame->loose;
        } elseif ($frame->kind === Frame::ITEM && $frame->task !== null) {
            $this->releasedTask = new ListItemTask(TaskMark::from($frame->task));
        } elseif ($frame->kind === Frame::QUOTE) {
            $leaves->quoteFact($frame);
        }
        $this->releasedAttrs = $frame->attrs?->finishTyped();
        $this->releasedPos = $leaves->positions?->typedPosition($frame->start, $frame->end);
        $this->releasedLang = $frame->attrs?->lang;
        if ($this->inline) {
            $this->spans = $frame->spans;
        }
        $this->released = true;
        $this->frame = null;
    }

    /**
     * A caption reads its target's frame: the block closes from the frame again.
     */
    public function retain(Frame $frame): void
    {
        $this->frame = $frame;
        $this->released = false;
    }

    /**
     * The readonly node of this block and its subtree; each child builder goes once its node exists.
     *
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $enclosing The factory of the file the parent was parsed from.
     */
    public function toNode(TypedLeafFactory $enclosing): Node
    {
        if ($this->released && $this->leaves === null && !$this->claimable) {
            return $this->inline
                ? $this->inlineNode($enclosing) : $this->releasedContainer($enclosing);
        }
        $leaves = $this->leaves ?? $enclosing;
        if ($this->claimable) {
            return $this->claimedNode($leaves);
        }
        $frame = $this->frame;
        if ($this->inline) {
            $node = $this->inlineNode($leaves);
        } elseif ($this->leaf) {
            $node = $leaves->withFollowers($this->closed ?? $leaves->create($this->frame()), $this->closeChildren($leaves));
            if ($this->expansion !== null && $node instanceof IncludeNode) {
                $node = $node->withChildren($leaves->blockChildren($this->closeAll($this->expansion->children, $leaves)));
            }
        } else {
            $node = $this->released
                ? $this->releasedContainer($leaves) : $leaves->container($this->frame(), $this->closeChildren($leaves));
        }
        if ($frame === null) {
            return $node;
        }
        if ($this->caption === null) {
            $frame->handle = $node;
        } else {
            // The copy takes the resolved content; the directive's own caption is parsed again, unresolved (C2-N-074).
            $copy = $node instanceof IncludeNode && $this->expansion?->copiesCaption === true
                ? $leaves->captionCopy($this->caption, $this->hardBreaks) : null;
            $captioned = $leaves->withCaption($node, $this->caption, $frame, $this->hardBreaks);
            $frame->handle = $copy === null ? $captioned : $this->withCopy($captioned, $copy);
        }

        return $frame->handle;
    }

    /**
     * C2-N-072: the code block or table of a code or delimited table include carries a copy of the directive's caption,
     * without positions; the resolve numbers the copy only.
     */
    private function withCopy(Node $node, Caption $copy): Node
    {
        if (!$node instanceof IncludeNode) {
            return $node;
        }
        $child = $node->children[0] ?? null;

        return match (true) {
            $child instanceof CodeBlock => $node->withChildren([$child->withCaption($copy)]),
            $child instanceof Table => $node->withChildren([$child->withCaption($copy)]),
            default => $node,
        };
    }

    private function claimedNode(TypedLeafFactory $leaves): Node
    {
        $this->claimable = false;
        $scope = $leaves->claimScope();
        if ($scope === null) {
            return $this->toNode($leaves);
        }
        $scope->depth++;
        try {
            return $this->toNode($leaves);
        } finally {
            $scope->depth--;
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function closeChildren(TypedLeafFactory $leaves): array
    {
        $items = $this->children;
        $this->children = [];
        $children = [];
        for ($at = 0, $count = count($items); $at < $count; $at++) {
            $child = $items[$at];
            unset($items[$at]);
            $children[] = $child instanceof self ? $child->toNode($leaves) : $child;
        }

        return $children;
    }

    /**
     * `closeChildren()` for a block that holds block content only.
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function closeBlockChildren(TypedLeafFactory $leaves): array
    {
        $items = $this->children;
        $this->children = [];
        $children = [];
        for ($at = 0, $count = count($items); $at < $count; $at++) {
            $child = $items[$at];
            unset($items[$at]);
            $node = $child instanceof self ? $child->toNode($leaves) : $child;
            $children[] = $node instanceof BlockContent ? $node : throw new LogicException('Typed block content is required');
        }

        return $children;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Block\TypedFrameBuilder> $items
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $leaves
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function closeAll(array $items, TypedLeafFactory $leaves): array
    {
        $nodes = [];
        foreach ($items as $item) {
            $nodes[] = $item instanceof self ? $item->toNode($leaves) : $item;
        }

        return $nodes;
    }

    private function inlineNode(TypedLeafFactory $leaves): Node
    {
        if ($this->frozen !== null) {
            $children = $this->frozen;
            $this->frozen = null;
        } elseif ($this->paired === null) {
            $spans = $this->spans();
            $children = $leaves->inlines->plainText($spans, $this->hardBreaks ? InlineSyntax::HARD_BREAKS : 0)
                ?? $leaves->plainInline($spans, $this->hardBreaks);
        } else {
            $children = $leaves->drainInline($this->paired);
            $this->paired = null;
        }

        if (!$this->released) {
            return $leaves->inlineParent($this->frame(), $children, $this->generatedId);
        }
        $attrs = $this->releasedAttrs;
        $pos = $this->releasedPos;
        $lang = $this->releasedLang;

        // Positional arguments: this runs once per released block.
        return $this->kind === Frame::TERM
            ? new DefinitionTerm($children, $attrs, null, $pos, null, null, null, $lang)
            : new Paragraph($children, null, $attrs, null, $pos, null, null, null, $lang);
    }

    /**
     * @throws \LogicException
     */
    private function releasedContainer(TypedLeafFactory $leaves): Node
    {
        $attrs = $this->releasedAttrs;
        $pos = $this->releasedPos;
        $lang = $this->releasedLang;

        return match ($this->kind) {
            Frame::LIST => new ListNode(
                $this->closeChildren($leaves),
                $this->releasedMarker ?? throw new LogicException('List marker is missing'),
                $this->releasedLoose ? ListSpacing::Loose : ListSpacing::Tight,
                $attrs,
                null,
                $pos,
                null,
                null,
                null,
                $lang,
            ),
            Frame::ITEM => new ListItem(
                $this->closeBlockChildren($leaves),
                $this->releasedTask,
                $attrs,
                null,
                $pos,
                null,
                null,
                null,
                $lang,
            ),
            Frame::QUOTE => new BlockQuote($this->closeBlockChildren($leaves), null, $attrs, null, $pos, null, null, null, $lang),
            Frame::DESC => new DefinitionDescription($this->closeBlockChildren($leaves), $attrs, null, $pos, null, null, null, $lang),
            Frame::DLIST => new DefinitionList($this->closeChildren($leaves), $attrs, null, $pos, null, null, null, $lang),
            default => throw new LogicException('Only released containers take their children later'),
        };
    }

    public function append(Node|self $child, int $start): void
    {
        $this->children[] = $child;
        $this->starts[] = $start;
    }

    /**
     * C2-B-091: a block is placed by its own start, not by the attribute lines it took across a comment line.
     */
    public function place(Node|self $child, int $start, int $key): void
    {
        $at = count($this->children);
        if ($at === 0 || $this->starts[$at - 1] <= $key) {
            $this->children[] = $child;
            $this->starts[] = $start;

            return;
        }
        while ($at > 0 && $this->starts[$at - 1] > $key) {
            $at--;
        }
        array_splice($this->children, $at, 0, [$child]);
        array_splice($this->starts, $at, 0, [$start]);
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    public function cut(int $from): array
    {
        $cut = array_slice($this->children, $from);
        // Popped, not spliced: a splice copies the whole list, for every caption of a long document.
        for ($left = count($cut); $left > 0; $left--) {
            array_pop($this->children);
            array_pop($this->starts);
        }

        return $cut;
    }
}
