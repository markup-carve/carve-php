<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * A task box only where cmark-gfm's tasklist extension reads one (carve-php#2366, carve#7080): at the start of an
 * item's first paragraph, on a line that holds one container marker, with a space or tab after the pair.
 */
final class TaskMarkerParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('[ ]', '[x]');
    }

    public function parse(InlineParserContext $context): bool
    {
        $paragraph = $context->getContainer();
        $item = $paragraph->parent();
        if ($paragraph->hasChildren() || !$paragraph instanceof Paragraph || !$item instanceof ListItem) {
            return false;
        }
        $cursor = $context->getCursor();
        $after = $cursor->peek(3);
        if (($after !== ' ' && $after !== "\t") || self::markers($paragraph) !== 1) {
            return false;
        }
        $state = $cursor->saveState();
        $cursor->advanceBy(3);
        if ($cursor->getNextNonSpaceCharacter() === null) {
            $cursor->restoreState($state);

            return false;
        }
        $paragraph->appendChild(new TaskListItemMarker($context->getFullMatch() !== '[ ]'));

        return true;
    }

    /**
     * The container markers on the paragraph's first line: one per enclosing quote, as a paragraph never starts on a
     * lazy line, and one per item that starts on that line.
     */
    private static function markers(AbstractBlock $paragraph): int
    {
        $line = $paragraph->getStartLine();
        $count = 0;
        for ($node = $paragraph->parent(); $node instanceof AbstractBlock; $node = $node->parent()) {
            if ($node instanceof BlockQuote || ($node instanceof ListItem && $node->getStartLine() === $line)) {
                $count++;
            }
        }

        return $count;
    }
}
