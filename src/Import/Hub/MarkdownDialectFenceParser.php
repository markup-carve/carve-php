<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\MarkdownParserStateInterface;

/**
 * Internal engine type.
 *
 * @internal
 */
final class MarkdownDialectFenceParser extends AbstractBlockContinueParser implements BlockStartParserInterface
{
    private MarkdownDialectFence $block;

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        if ($cursor->isIndented() || $cursor->getNextNonSpaceCharacter() !== ':') {
            return BlockStart::none();
        }
        $line = ltrim(rtrim($cursor->getRemainder(), "\r\n"), " \t");
        if (preg_match('/\A:{3,}(?:[ \t].*|)\z/s', $line) !== 1) {
            return BlockStart::none();
        }
        $cursor->advanceToEnd();
        $parser = new self();
        $parser->block = new MarkdownDialectFence($line);

        return BlockStart::of($parser)->at($cursor);
    }

    public function getBlock(): MarkdownDialectFence
    {
        return $this->block;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        return BlockContinue::none();
    }
}
