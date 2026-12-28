<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: the blocks that the writer leaves out, since their marker alone reads back as text.
 *
 * @internal
 */
trait LeavesOutEmptyMarkers
{
    /**
     * C2-W-117: whether the marker of `$node` stands before `$children` that write no content, so it reads back as text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function holdNoContent(Node $node, array $children): bool
    {
        if (!$node instanceof Heading && !$node instanceof DefinitionTerm) {
            return false;
        }
        foreach ($children as $child) {
            if (!$child instanceof SoftBreak && !($child instanceof Text && $child->value === '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the writer writes nothing for `$node`, which has `$children`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function isUnwritten(Node $node, array $children): bool
    {
        return $node instanceof Paragraph ? $children === [] : $this->holdNoContent($node, $children);
    }
}
