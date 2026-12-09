<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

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
