<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Reference\ReferenceInterface;

/**
 * The library's footnote parser strips the first continuation line's whole indent from every later line;
 * cmark-gfm strips four columns, so a shallower lazy line kept its text and a list item kept its content column.
 *
 * @internal
 */
final class FootnoteParser extends AbstractBlockContinueParser
{
    /**
     * @var int
     */
    private const CONTINUATION_COLUMNS = 4;

    private Footnote $block;

    public function __construct(ReferenceInterface $reference)
    {
        $this->block = new Footnote($reference);
    }

    public function getBlock(): Footnote
    {
        return $this->block;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        if ($cursor->isBlank()) {
            return BlockContinue::at($cursor);
        }
        if ($cursor->isIndented()) {
            $cursor->advanceBy(self::CONTINUATION_COLUMNS, true);

            return BlockContinue::at($cursor);
        }

        return BlockContinue::none();
    }

    /**
     * As the library's list item: a blank line after the note belongs to what contains it, which may be a loose list.
     */
    public function closeBlock(): void
    {
        $last = $this->block->lastChild();
        $this->block->setEndLine($last instanceof AbstractBlock ? $last->getEndLine() : $this->block->getStartLine());
    }

    public function isContainer(): bool
    {
        return true;
    }

    public function canContain(AbstractBlock $childBlock): bool
    {
        return true;
    }
}
