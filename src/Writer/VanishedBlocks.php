<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-016, C2-W-124: the blocks whose source holds only blanks and line endings, so they read back as no block.
 *
 * @internal
 */
final readonly class VanishedBlocks
{
    use LeavesOutEmptyMarkers;

    /**
     * What keeps a line: a character, or a CR in front of the one that the line ending takes.
     *
     * @var string
     */
    private const KEPT = '/[^ \t\r\n]|\r[ \t]*\r/';

    public function __construct(private NodeRead $read)
    {
    }

    public function has(Node $block): bool
    {
        if (!$block instanceof Paragraph) {
            return $this->isUnwritten($block, $this->read->childList($block));
        }
        $lines = '';
        foreach ($block->children as $child) {
            if ((!$child instanceof Text && !$child instanceof SoftBreak) || BraceBlock::of($child) !== '') {
                return false;
            }
            $lines .= $child instanceof Text ? $child->value : "\n";
        }

        return BraceBlock::of($block) === '' && preg_match(self::KEPT, $lines) === 0;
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
