<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Node;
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
     * Source start of each child, parallel to `$children`.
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
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param bool $hardBreaks
     * @param bool $leaf A leaf whose node is made when the document closes, after its definitions are known.
     * @param \MarkupCarve\Carve\Ast\Node|null $closed A leaf already closed before a caption attached to it.
     */
    public function __construct(
        public Frame $frame,
        public bool $hardBreaks = false,
        public bool $leaf = false,
        public ?Node $closed = null,
    ) {
        $this->inline = isset(self::INLINE_KINDS[$frame->kind]);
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
