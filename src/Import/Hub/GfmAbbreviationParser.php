<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\MarkdownParserStateInterface;
use MarkupCarve\Carve\Engine;

/**
 * Internal engine type.
 *
 * @internal
 */
final class GfmAbbreviationParser extends AbstractBlockContinueParser implements BlockStartParserInterface
{
    private GfmAbbreviation $block;

    public function __construct(string $source = '')
    {
        $this->block = new GfmAbbreviation($source);
    }

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        $host = $parserState->getActiveBlockParser()->getBlock();
        if (
            !$host instanceof Document && !$host instanceof BlockQuote && !$host instanceof ListItem
            && !$host instanceof GfmAbbreviation && !$host instanceof Paragraph
            && !$host instanceof Heading && !$host instanceof ThematicBreak
        ) {
            return BlockStart::none();
        }
        if ($cursor->isIndented() || $cursor->getNextNonSpaceCharacter() !== '*') {
            return BlockStart::none();
        }
        $source = trim($cursor->getRemainder(), " \t");
        if (preg_match('/\A\*\[[^\]\r\n]+\]:[ \t]+\S[^\r\n]*\z/', $source) !== 1) {
            return BlockStart::none();
        }
        // The released GFM bridge leaves a definition-shaped line with a strong run as paragraph text.
        if (GfmAbbreviationExpansion::hasStrong($source)) {
            return BlockStart::none();
        }
        $tree = json_decode(Engine::toJson($source), true);
        $children = is_array($tree) ? ($tree['children'] ?? null) : null;
        if (
            !is_array($children) || count($children) !== 1 || !is_array($children[0])
            || ($children[0]['type'] ?? null) !== 'abbreviation_def'
        ) {
            return BlockStart::none();
        }
        $cursor->advanceToEnd();

        return BlockStart::of(new self($source))->at($cursor);
    }

    public function getBlock(): GfmAbbreviation
    {
        return $this->block;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        return BlockContinue::none();
    }
}
