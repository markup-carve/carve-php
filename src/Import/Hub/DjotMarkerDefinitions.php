<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Utility\IndentationHelper;

/**
 * The library reads a reference definition, a note or an attribute group that starts a definition item as text of its
 * term. djot.js reads it as a block, and the first paragraph after it as the term. The first line of such a block is
 * marked, so that the library leaves the term empty and reads the whole item as blocks, in the authored order.
 *
 * @internal
 */
trait DjotMarkerDefinitions
{
    /**
     * @var string List markers in front of a definition marker, those before the innermost one in the first group.
     */
    private const ITEM_DEFINITION = '/\A((?:(?:[-+*]|\(?+(?:[0-9]+|[A-Za-z]+)[.)])[ \t]++(?:\[[ xX]\][ \t]++)?+)*)'
        . '(?:[-+*]|\(?+(?:[0-9]+|[A-Za-z]+)[.)])[ \t]++(?:\[[ xX]\][ \t]++)?+:(?=[ \t]|\z)/';

    /**
     * @var string White space and the marks of `DjotAttributeLines`.
     */
    private const LINE_END = " \t\0\x01";

    /**
     * @var list<int>|null The line of each document line, where a line has other tabs than its source.
     */
    private ?array $documentMap = null;

    private bool $hasItemDefinitions = false;

    /**
     * @var array<array<string>|null> The result of `scannedLines()` for each open body.
     */
    private array $scanned = [];

    private string $blockMark = '';

    /**
     * @var array<int, true> The lines that `spaceQuotes()` changed.
     */
    private array $spacedLines = [];

    /**
     * @param array<string> $lines
     * @param int $start
     *
     * @return list<int> The marked lines.
     */
    private function markItemBlocks(array &$lines, int $start): array
    {
        $marked = [];
        $base = strspn($lines[$start], " \t");
        $blank = false;
        for ($at = $start; isset($lines[$at]); $at++) {
            $line = $lines[$at];
            if (IndentationHelper::isBlankLine($line)) {
                $blank = true;

                continue;
            }
            $column = strspn($line, " \t");
            if ($column <= $base && preg_match('/\A[ \t]*:(?:[ \t]|\z)/', $line) === 1) {
                $first = $this->itemBlockLine($lines, $at, $column);
                if ($first !== null) {
                    $this->markBlock($lines, $first);
                    $marked[] = $first;
                    $at = $first;
                }
            } elseif ($column <= $base && ($blank || $this->isBlockElementStart(ltrim($line, " \t")))) {
                break;
            }
            $blank = false;
        }

        return $marked;
    }

    /**
     * The line on which a definition, note or attribute group starts the item at `$at`, or null.
     *
     * @param array<string> $lines
     * @param int $at
     * @param int $marker The column of the item's `:`.
     */
    private function itemBlockLine(array &$lines, int $at, int $marker): ?int
    {
        $item = $this->textColumnOf($lines, $at);
        $column = $marker + 1 + strspn($lines[$at], " \t", $marker + 1);
        if ($column === strlen($lines[$at])) {
            $at++;
            if (!isset($lines[$at]) || $this->textColumnOf($lines, $at) <= $item) {
                return null;
            }
            $column = strspn($lines[$at], " \t");
        }
        $line = $lines[$at];
        $text = substr($line, $column);
        if (!str_starts_with($text, '{')) {
            $opens = str_starts_with($text, '[')
                && (preg_match('/\A\[\^[^\]]+\]:(?:[ \t]|\z)/', $text) === 1 || preg_match(self::REFERENCE_DEFINITION, $text) === 1);

            return $opens ? $at : null;
        }
        $lines[$at] = $text;
        $run = $this->attributeRun($lines, $at);
        $lines[$at] = $line;

        // A group left open by a line outside the item is a paragraph that takes no lazy line.
        return $run->taken || ($run->dedented && $this->textColumnOf($lines, $at + $run->lines) <= $item) ? $at : null;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     */
    private function markBlock(array &$lines, int $at): void
    {
        $lines[$at] .= $this->blockMark;
        $this->djotTables->marked[(string)preg_replace('/\A[ \t]*+(?::[ \t]++)?/', '', $lines[$at])] = true;
        // The line has to stay the end of its source line.
        $source = $this->sourceIndex($at);
        if (isset($this->sourceLines[$source])) {
            $this->sourceLines[$source] .= $this->blockMark;
        }
    }

    /**
     * @param int $source The source line of a line that `markBlock()` may have marked.
     */
    private function unmarkSource(int $source): void
    {
        if (str_ends_with($this->sourceLines[$source] ?? '', $this->blockMark)) {
            $this->sourceLines[$source] = substr($this->sourceLines[$source], 0, -strlen($this->blockMark));
        }
    }

    /**
     * The lines as the library has to scan them for the end of a list item: a `:` left of the first one of its list is
     * moved into the column of that one. djot.js compares the lines below a `:` with the first item of the list as
     * well, the library with that `:` alone, so a block that ended the definitions was open text to it.
     *
     * @param array<string> $lines
     *
     * @return array<string>|null Null where no line moves.
     */
    private function scannedLines(array $lines): ?array
    {
        $moved = false;
        $first = $item = PHP_INT_MAX;
        $blank = false;
        $lists = [];
        foreach ($lines as $at => $line) {
            $text = ltrim($line, " \t");
            if ($text === '') {
                $blank = true;

                continue;
            }
            $column = $this->textColumnOf($lines, $at);
            if ($this->listParser->parseListItemMarker($text) !== null && $text[0] !== ':') {
                $lists = $this->listsWith($lists, $column);
            }
            if (preg_match(self::ITEM_DEFINITION, $text, $match) === 1) {
                // Only an item of the same list can be left of its first one.
                $item = max($column + strlen($match[1]), $lists[array_key_last($lists)] ?? 0);
                $first = $column + strlen($match[0]) - 1;
            } elseif (preg_match('/\A:(?:[ \t]|\z)/', $text) === 1 && $column > $item) {
                if ($column < $first) {
                    $lines[$at] = str_repeat(' ', $first - $column) . $line;
                    $moved = true;
                }
            } elseif ($column <= $first && ($blank || $this->isBlockElementStart($text))) {
                $first = $item = PHP_INT_MAX;
            }
            $blank = false;
        }

        return $moved ? $lines : null;
    }

    /**
     * @param list<int> $lists The column of the first item of each open list, outermost first.
     * @param int $column The column of the next item.
     *
     * @return list<int>
     */
    private function listsWith(array $lists, int $column): array
    {
        $last = array_key_last($lists);
        while ($last > 0 && $column <= $lists[$last - 1]) {
            array_pop($lists);
            $last--;
        }
        if ($last === null || $column > $lists[$last]) {
            $lists[] = $column;
        }

        return $lists;
    }

    /**
     * The suffix that marks a line which opens the body of a definition: white space, so that the line reads as without
     * it, and no line ends with it. Of n + 1 different suffixes at most n end one of n lines.
     *
     * @param string $input
     * @param array<string> $lines
     */
    private function newBlockMark(string $input, array $lines): string
    {
        $mark = "\t \t \t ";
        if (!str_contains($input, $mark)) {
            return $mark;
        }
        $width = strlen(decbin(count($lines)));
        $ends = [];
        foreach ($lines as $line) {
            $ends[substr($line, -$width - 1)] = true;
        }
        $number = 0;
        do {
            $mark = strtr(sprintf('%0' . $width . 'b', $number++), '01', " \t") . "\t";
        } while (isset($ends[$mark]));

        return $mark;
    }

    /**
     * Spaces for the tabs between the container markers of the lines that have a quote or list marker. A tab is one
     * column, but the library counts the columns of such a line from its innermost container only.
     *
     * @param array<int, string> $lines
     *
     * @return array<int, string>
     */
    private function spaceQuotes(array $lines): array
    {
        foreach ($lines as $index => $line) {
            // A tab before a task box makes the box text.
            if (
                str_contains($line, "\t") && preg_match(DjotAttributeLines::MARKERS, $line, $markers) === 1
                && preg_match('/[-+*]\t\[[ xX]\]/', $line) !== 1
            ) {
                $lines[$index] = strtr($markers[0], "\t", ' ') . substr($line, strlen($markers[0]));
                $this->spacedLines[$index] = true;
                $this->documentMap ??= array_keys($lines);
            }
        }

        return $lines;
    }

    /**
     * Inline text with the tabs that `spaceQuotes()` replaced: what looks like a marker can be text.
     *
     * @param string $text
     * @param int $line
     * @param array<int, int>|null $lineMap
     */
    public function authoredTabs(string $text, int $line, ?array $lineMap): string
    {
        if ($this->spacedLines === []) {
            return $text;
        }
        $parts = explode("\n", $text);
        foreach ($parts as $index => $part) {
            $source = $lineMap[$index] ?? $line + $index;
            if (!isset($this->spacedLines[$source])) {
                continue;
            }
            // Spaces at the end of the line can be cut off already, also one that stands for a tab.
            $width = strlen(rtrim($part, self::LINE_END));
            $rest = substr($this->codeLines[$source], strlen(rtrim($this->codeLines[$source], self::LINE_END)) - $width);
            $authored = substr($rest, 0, max(strlen($part), strlen(rtrim($rest, ' '))));
            if ($width > 0 && str_starts_with(strtr($authored, "\t", ' '), strtr($part, "\t", ' '))) {
                $parts[$index] = $authored;
            }
        }

        return implode("\n", $parts);
    }
}
