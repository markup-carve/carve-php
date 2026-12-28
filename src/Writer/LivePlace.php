<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * A node on the walk of `LiveConstructs`.
 *
 * @internal
 */
final class LivePlace
{
    /**
     * Whether a break below the node can split it over two lines of a table row (C2-W-098).
     */
    private bool $isSplit = false;

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array{int, int}|null $range The range of the node, or of a node above it.
     * @param self|null $above
     * @param bool $isCopied Whether the writer copies the source of a node above.
     * @param bool $inCell
     * @param string $run The text of the run of texts that the node starts.
     * @param \MarkupCarve\Carve\Writer\LiveSlot|null $slot The slot that the node stands in, unless it is one of the children.
     * @param bool $isReported Whether the write names a loss of the node or of one above it.
     * @param bool $isInline Whether a cell or a caption holds the node. The writer spells the slots of a block in it as its text.
     * @param bool $isBlank Whether the node is an empty code or math span that no other one joins. What stands behind it is text.
     */
    public function __construct(
        public readonly Node $node,
        public readonly ?array $range = null,
        public readonly ?self $above = null,
        public readonly bool $isCopied = false,
        public readonly bool $inCell = false,
        public readonly string $run = '',
        public readonly ?LiveSlot $slot = null,
        public readonly bool $isReported = false,
        public readonly bool $isInline = false,
        public readonly bool $isBlank = false,
    ) {
    }

    public function isSplit(): bool
    {
        return $this->isSplit;
    }

    public function splitAbove(): void
    {
        for ($place = $this->above; $place !== null && $place->inCell && !$place->isSplit; $place = $place->above) {
            $place->isSplit = true;
        }
    }
}
