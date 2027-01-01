<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Node;
use Djot\Parser\Utility\IndentationHelper;
use WeakMap;

/**
 * Which blank lines make a list loose in djot.js.
 *
 * @internal
 */
trait DjotListTightness
{
    /**
     * @var array<int, true> The source lines of the blanks that belong to a note or a refused attribute group.
     */
    private array $noteBlanks = [];

    /**
     * @var \WeakMap<\Djot\Node\Block\ListItem, array{line: int, loose: bool, list: bool, endsInList: bool}> The first
     *   source line of an item read as blocks, whether a blank line spaces its blocks, and whether the first and the
     *   last one is a list.
     */
    private WeakMap $itemBodies;

    /**
     * @var array<array<int, true>> The lines a block starts at, per open body.
     */
    private array $bodyStarts = [];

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
        // The body of an item ends before the blank lines that follow it.
        $at = $source($count - 1) + 1;
        while ($at > 0 && isset($this->sourceLines[$at]) && trim($this->sourceLines[$at], " \t>") === '') {
            $this->noteBlanks[$at++] = true;
        }
    }

    /**
     * @param \Djot\Node\Block\ListItem $item
     * @param array<string> $lines
     * @param array<int, true> $starts
     * @param array<int>|null $lineMap
     */
    private function recordItemBody(ListItem $item, array $lines, array $starts, ?array $lineMap): void
    {
        $body = ['line' => $lineMap[0] ?? -1, 'loose' => false, 'list' => false, 'endsInList' => false];
        $blank = false;
        $first = true;
        // The library reads the text of an item without its blocks, so the lines start below it.
        $text = $this->djotInline->firstLine($item->getChildren()[0] ?? $item);
        if ($text !== null && $text < $body['line']) {
            $body['line'] = $text;
            $first = false;
        }
        foreach ($lines as $at => $line) {
            if (IndentationHelper::isBlankLine($line)) {
                $source = $lineMap[$at] ?? -1;
                $blank = $blank || ($source >= 0 && !isset($this->noteBlanks[$source]));
            } elseif (isset($starts[$at])) {
                $list = $this->opensList(ltrim($line, " \t"));
                $body['loose'] = $body['loose'] || ($blank && !$list && !$body['endsInList']);
                $body['list'] = $first ? $list : $body['list'];
                $body['endsInList'] = $list;
                $first = false;
                $blank = false;
            }
        }
        $this->itemBodies[$item] = $body;
    }

    private function opensList(string $text): bool
    {
        return preg_match('/\A(?:[-*][ \t]*){3,}\0?\z/', $text) !== 1 && $this->listParser->parseListItemMarker($text) !== null;
    }

    /**
     * The library makes a list loose for each blank line above an item. In djot.js one above an empty item counts for
     * the item after it, and one above an item that starts with a list, or one a note holds, does not count. A list
     * that ends in an empty item keeps the reading of the library, as the shared import fixtures expect. A task box is
     * content of its own in front of a list.
     */
    private function tightenList(?Node $list): void
    {
        if (!$list instanceof ListBlock || $list->isTight()) {
            return;
        }
        $endsInList = true;
        $body = null;
        $isTask = $list->getListType() === ListBlock::TYPE_TASK;
        foreach ($list->getChildren() as $item) {
            $body = $item instanceof ListItem ? $this->itemBody($item) : null;
            if ($body === null) {
                // Only an empty item has no line.
                if ($item->hasChildren() || $isTask) {
                    return;
                }
                $endsInList = false;

                continue;
            }
            if ($body['loose'] || (!$endsInList && ($isTask || !$body['list']) && $this->isBlankAbove($body['line']))) {
                return;
            }
            $endsInList = $body['endsInList'];
        }
        if ($body !== null) {
            $list->setTight(true);
        }
    }

    /**
     * @return array{line: int, loose: bool, list: bool, endsInList: bool}|null
     */
    private function itemBody(ListItem $item): ?array
    {
        if (isset($this->itemBodies[$item])) {
            return $this->itemBodies[$item];
        }
        $first = $item->getChildren()[0] ?? null;
        $line = $first === null ? null : $this->djotInline->firstLine($first);

        return $line === null ? null : ['line' => $line, 'loose' => false, 'list' => false, 'endsInList' => false];
    }

    /**
     * Whether a blank line that no note holds is above the item whose content starts at the source line.
     */
    private function isBlankAbove(int $line): bool
    {
        $above = $line - 1;
        while (preg_match('/\A[ \t>]*(?:[-*+]|\(?[0-9a-zA-Z]+[.)])(?: \[[ xX]\])?[ \t]*\z/', $this->sourceLines[$above] ?? '') === 1) {
            $above--;
        }

        return $above >= 0 && !isset($this->noteBlanks[$above]) && trim($this->sourceLines[$above], " \t>") === '';
    }
}
