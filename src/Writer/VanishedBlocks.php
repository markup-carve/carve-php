<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;

/**
 * C2-W-016, C2-W-124: the blocks whose source holds only blanks and line endings, so they read back as no block.
 *
 * @internal
 */
final readonly class VanishedBlocks
{
    use LeavesOutEmptyMarkers;

    private BlankNodes $blanks;

    public function __construct(private NodeRead $read)
    {
        $this->blanks = new BlankNodes($read);
    }

    public function has(Node $block): bool
    {
        if (!$block instanceof Paragraph) {
            return $this->isUnwritten($block, $this->read->childList($block));
        }

        return BraceBlock::of($block) === '' && $this->blanks->areBlank($block->children);
    }

    /**
     * Whether a paragraph at or below `$node` holds only one empty text, for whose loss the local write has no report.
     */
    public function hasEmptyParagraph(Node $node): bool
    {
        if ($node instanceof Paragraph) {
            return $this->read->isPlainEmptyParagraph($node);
        }
        foreach ($this->read->childList($node) as $child) {
            if (!$child instanceof InlineContent && $this->hasEmptyParagraph($child)) {
                return true;
            }
        }

        return false;
    }
}
