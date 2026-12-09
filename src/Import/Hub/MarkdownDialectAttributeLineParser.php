<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Block\Paragraph;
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
final class MarkdownDialectAttributeLineParser extends AbstractBlockContinueParser implements BlockStartParserInterface
{
    private MarkdownDialectAttributeLine $block;

    public function __construct(private readonly MarkdownDialect $dialect)
    {
    }

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        if (
            $cursor->isIndented() || $cursor->getNextNonSpaceCharacter() !== '{'
            || $parserState->getActiveBlockParser()->getBlock() instanceof Paragraph
        ) {
            return BlockStart::none();
        }
        $payload = trim($cursor->getRemainder(), " \t\r\n");
        if (
            !str_starts_with($payload, '{') || !str_ends_with($payload, '}')
            || $this->dialect->attributes($payload) === null || trim(substr($payload, 1, -1)) === ''
        ) {
            return BlockStart::none();
        }
        $cursor->advanceToEnd();
        $parser = new self($this->dialect);
        $parser->block = new MarkdownDialectAttributeLine($payload);

        return BlockStart::of($parser)->at($cursor);
    }

    public function getBlock(): MarkdownDialectAttributeLine
    {
        return $this->block;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        return BlockContinue::none();
    }
}
