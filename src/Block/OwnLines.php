<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use WeakMap;

/**
 * The position of a captioned block below its attribute lines, by the position of the block. The render of Carve
 * source writes it on the element inside the figure, the figure keeping the attribute line (C2-H-016, C2-H-062).
 *
 * @internal
 */
final class OwnLines
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Value\Position, \MarkupCarve\Carve\Ast\Value\Position>
     */
    private WeakMap $lines;

    public function __construct()
    {
        $this->lines = new WeakMap();
    }

    public function record(Position $block, Position $own): void
    {
        $this->lines[$block] = $own;
    }

    /**
     * The position of the block without its attribute lines, or `$block` itself.
     */
    public function of(?Position $block): ?Position
    {
        return $block === null ? null : ($this->lines[$block] ?? $block);
    }

    /**
     * The own lines of the same blocks in a view built from copies of the parse's nodes (a heading shift, a claimed
     * extension resolved again): the captioned blocks (C2-H-062) and the claimed fences around them found by their
     * offsets, as `EngineOwnStarts` finds them.
     */
    public function along(Document $view): self
    {
        $byOffsets = [];
        foreach ($this->lines as $block => $own) {
            $byOffsets[$block->startOffset . ':' . $block->endOffset] = $own;
        }
        $copy = new self();
        if ($byOffsets === []) {
            return $copy;
        }
        foreach ((new NodeWalker($view))->walk() as $node) {
            $captioned = $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote;
            $pos = $captioned || $node instanceof BlockExtension ? $node->pos : null;
            $own = $pos === null ? null : $byOffsets[$pos->startOffset . ':' . $pos->endOffset] ?? null;
            if ($own !== null) {
                $copy->record($pos, $own);
            }
        }

        return $copy;
    }

    /**
     * The own start offset of each recorded block, by its start and end offsets.
     *
     * @return array<string, int>
     */
    public function starts(): array
    {
        $starts = [];
        foreach ($this->lines as $block => $own) {
            $starts[$block->startOffset . ':' . $block->endOffset] = $own->startOffset;
        }

        return $starts;
    }
}
