<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * One block of the block pass, without its fields or inline content (`OutlineSink`).
 *
 * @internal
 */
final class BlockOutline
{
    /**
     * @var array<int, \MarkupCarve\Carve\Block\BlockOutline>
     */
    public array $children = [];

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $start
     * @param int $end
     * @param array<int> $lines The content line spans of a paragraph, heading or term: flat start/end byte offsets.
     */
    public function __construct(
        public readonly NodeType $type,
        public int $start,
        public int $end,
        public readonly array $lines = [],
    ) {
    }

    /**
     * Whether the first block is a paragraph inside the given containers, outermost first.
     *
     * @param array<string> $containers
     */
    public function firstIsParagraph(array $containers): bool
    {
        $node = $this->children[0] ?? null;
        foreach ($containers as $type) {
            if ($node === null || $node->type->value !== $type) {
                return false;
            }
            $node = $node->children[0] ?? null;
        }

        return $node !== null && $node->type === NodeType::Paragraph;
    }
}
