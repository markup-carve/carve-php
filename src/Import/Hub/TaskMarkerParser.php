<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * A task box at the start of a list item's first paragraph in any container, as the GFM text defines a task list item
 * (carve-js#6112), but only with a space or tab after the pair on that line (carve-php#2366).
 *
 * @internal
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
        if (
            $paragraph->hasChildren()
            || !$paragraph instanceof Paragraph
            || !$item instanceof ListItem
            || $paragraph->previous() !== null
        ) {
            return false;
        }
        $cursor = $context->getCursor();
        $after = $cursor->peek(3);
        if ($after !== ' ' && $after !== "\t") {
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
}
