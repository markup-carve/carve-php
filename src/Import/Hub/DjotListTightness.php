<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\ListBlock;
use Djot\Node\Node;
use Djot\Parser\Utility\IndentationHelper;

/**
 * Check whether a parsed list needs its nested-start tightness review.
 *
 * @internal
 */
trait DjotListTightness
{
    /**
     * @param \Djot\Node\Node|false $list
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param array{content: string} $marker
     */
    private function reviewListTightness(Node|false $list, array $lines, int $start, int $consumed, array $marker): bool
    {
        if (!$list instanceof ListBlock) {
            return false;
        }
        if ((new DjotQuoteBoundary($this->djotFences, $this->djotLists))->spacesList($lines, $start, $consumed, $marker)) {
            $list->setTight(false);

            return false;
        }

        return !$list->isTight();
    }

    /**
     * A list-looking line inside a code fence is literal content, including a line after a blank. A line at or left of
     * the column of the item holding the fence ends that item, and the fence with it.
     *
     * @param string $line
     * @param array{char: string, length: int, fence: string, info: string, indent: string}|null $fence
     * @param int $owner
     */
    private function skipFencedListLine(string $line, ?array &$fence, int $owner): bool
    {
        if ($fence === null) {
            return false;
        }
        if (!IndentationHelper::isBlankLine($line) && strspn($line, " \t") <= $owner) {
            $fence = null;

            return false;
        }
        if ($this->fencedBlockParser->isCodeFenceCloser(ltrim($line, " \t"), $fence['char'], $fence['length'])) {
            $fence = null;
        }

        return true;
    }
}
