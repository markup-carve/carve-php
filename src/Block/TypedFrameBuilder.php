<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Include\TypedExpansion;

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
     * The scanner's builders of this block's own inline content, once resolution has paired them.
     *
     * @var array<\MarkupCarve\Carve\Node>|null
     */
    public ?array $paired = null;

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
     * The node of a released block without its children, made when the block closed.
     */
    private ?Node $head = null;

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

    public function holds(Frame $frame): bool
    {
        return $this->frame === $frame;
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

    public function head(): ?Node
    {
        return $this->head;
    }

    public function nodeType(): ?NodeType
    {
        if ($this->head !== null) {
            return $this->head->type();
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
     * A closed block makes its head now and lets the parser frame go, unless findings, ids or a role read it later.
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
        if ($this->inline) {
            $this->head = $leaves->inlineParent($frame, []);
            $this->spans = $frame->spans;
        } else {
            $this->head = $leaves->container($frame, []);
        }
        $this->frame = null;
    }

    /**
     * A caption reads its target's frame: the block closes from the frame again.
     */
    public function retain(Frame $frame): void
    {
        $this->frame = $frame;
        $this->head = null;
    }

    /**
     * The readonly node of this block and its subtree; each child builder goes once its node exists.
     *
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $enclosing The factory of the file the parent was parsed from.
     */
    public function toNode(TypedLeafFactory $enclosing): Node
    {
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
            $children = $this->closeChildren($leaves);
            $node = $this->head === null
                ? $leaves->container($this->frame(), $children) : $leaves->withChildren($this->head, $children);
        }
        if ($frame === null) {
            return $node;
        }
        $frame->handle = $this->caption === null
            ? $node : $leaves->withCaption($node, $this->caption, $frame, $this->hardBreaks);

        return $frame->handle;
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
        foreach (array_keys($items) as $at) {
            $child = $items[$at];
            unset($items[$at]);
            $children[] = $child instanceof self ? $child->toNode($leaves) : $child;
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
        if ($this->paired === null) {
            $children = $leaves->plainInline($this->spans(), $this->hardBreaks);
        } else {
            $children = $leaves->drainInline($this->paired);
            $this->paired = null;
        }

        return $this->head === null
            ? $leaves->inlineParent($this->frame(), $children, $this->generatedId)
            : $leaves->withInline($this->head, $children);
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
        array_splice($this->starts, $from);

        return array_splice($this->children, $from);
    }
}
