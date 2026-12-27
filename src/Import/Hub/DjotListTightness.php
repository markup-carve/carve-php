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
     * @var array<int, true> The source lines of the blanks that belong to a note.
     */
    private array $noteBlanks = [];

    /**
     * djot.js gives the blank lines in and after a note to the note, so they space no list around it.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param array<int>|null $lineMap
     */
    private function holdNoteBlanks(array $lines, int $start, int $consumed, ?array $lineMap): void
    {
        $source = static fn (int $at): int => $lineMap === null ? $at : ($lineMap[$at] ?? -1);
        for ($at = $start + 1, $count = count($lines); $at < $count; $at++) {
            if (IndentationHelper::isBlankLine($lines[$at])) {
                $this->noteBlanks[$source($at)] = true;
            } elseif ($at >= $start + $consumed) {
                return;
            }
        }
        // The body of an item ends before the blank lines that follow it; one without the quote markers of the note ends
        // the quote around the note.
        $quotes = substr_count(strstr($this->sourceLines[$source($start)] ?? '', '[^', true) ?: '', '>');
        $at = $source($count - 1) + 1;
        while (
            $at > 0 && isset($this->sourceLines[$at]) && trim($this->sourceLines[$at], " \t>") === ''
            && substr_count($this->sourceLines[$at], '>') >= $quotes
        ) {
            $this->noteBlanks[$at++] = true;
        }
    }

    /**
     * @param int $index
     * @param array<int>|null $lineMap
     */
    private function isNoteBlank(int $index, ?array $lineMap): bool
    {
        return isset($this->noteBlanks[$lineMap === null ? $index : ($lineMap[$index] ?? -1)]);
    }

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
