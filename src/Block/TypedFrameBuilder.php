<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Node;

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

    public ?string $generatedId = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public ?array $inlineChildren = null;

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
    }

    public function holdsInline(): bool
    {
        return in_array($this->frame->kind, [
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH, Frame::HEADING, Frame::TERM,
            Frame::SNIPPET_DEF, Frame::LEAF_EXTENSION,
        ], true);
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
