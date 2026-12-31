<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Node;
use Djot\Parser\Utility\IndentationHelper;

/**
 * The library reads a reference definition, a note or an attribute group that starts a definition item as text of its
 * term. djot.js reads it as a block, and the first paragraph after it as the term. The lines of such a block are handed
 * to the library as blank lines, which keeps the index of every other line, and are parsed on their own.
 *
 * @internal
 */
trait DjotMarkerDefinitions
{
    /**
     * @param array<string> $lines
     * @param int $start
     *
     * @return list<array{int, int, int}> The first line, the line after the last one and the column of each such block.
     */
    private function takeMarkerBlocks(array &$lines, int $start): array
    {
        $blocks = [];
        $base = strspn($lines[$start], " \t");
        $blank = false;
        for ($at = $start; isset($lines[$at]); $at++) {
            $line = $lines[$at];
            if (IndentationHelper::isBlankLine($line)) {
                $blank = true;

                continue;
            }
            $column = strspn($line, " \t");
            if ($column <= $base && preg_match('/^[ \t]*:(?:[ \t]|\z)/', $line) === 1) {
                $at = $this->takeItemBlocks($lines, $at, $column, $blocks) - 1;
            } elseif ($column <= $base && ($blank || $this->isBlockElementStart(ltrim($line, " \t")))) {
                break;
            }
            $blank = false;
        }

        return $blocks;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param int $marker The column of the item's `:`.
     * @param list<array{int, int, int}> $blocks
     *
     * @return int The line after the last one read, at least the one after the marker line.
     */
    private function takeItemBlocks(array &$lines, int $at, int $marker, array &$blocks): int
    {
        $from = $at;
        $column = $marker + 1 + strspn($lines[$at], " \t", $marker + 1);
        while (true) {
            $end = $this->markerBlockEnd($lines, $at, $column, $marker);
            if ($end === null) {
                return max($at, $from + 1);
            }
            if ($end > $at) {
                if ($lines[$at][$column] === '[') {
                    $blocks[] = [$at, $end, $column];
                }
                for ($k = $at; $k < $end; $k++) {
                    $lines[$k] = $k === $from ? substr($lines[$k], 0, $marker + 1) : '';
                }
            }
            $at = max($end, $from + 1);
            while (isset($lines[$at]) && IndentationHelper::isBlankLine($lines[$at])) {
                $at++;
            }
            $column = strspn($lines[$at] ?? '', " \t");
            if (!isset($lines[$at]) || $column <= $marker) {
                return $at;
            }
        }
    }

    /**
     * The line after the definition or attribute group at the column, `$at` when nothing is left on the line, or null
     * when another block starts there.
     *
     * @param array<string> $lines
     * @param int $at
     * @param int $column
     * @param int $marker
     */
    private function markerBlockEnd(array &$lines, int $at, int $column, int $marker): ?int
    {
        $text = substr($lines[$at], $column);
        if (IndentationHelper::isBlankLine($text)) {
            return $at;
        }
        if ($text[0] === '{') {
            return $this->markerGroupEnd($lines, $at, $text, $marker);
        }
        if (preg_match('/^\[\^[^\]]+\]:(?:[ \t]|\z)/', $text) === 1) {
            return $this->markerNoteEnd($lines, $at, $column);
        }
        if ($text[0] !== '[' || preg_match(self::REFERENCE_DEFINITION, $text) !== 1) {
            return null;
        }
        for ($end = $at + 1; preg_match('/^[ \t]*+[^ \t]++[ \t]*+\z/', $lines[$end] ?? '') === 1; $end++) {
            if (strspn($lines[$end], " \t") <= $column) {
                break;
            }
        }

        return $end;
    }

    /**
     * The line after the attribute groups at `$at`, or null when they belong to a block below them.
     *
     * @param array<string> $lines
     * @param int $at
     * @param string $text
     * @param int $marker
     */
    private function markerGroupEnd(array &$lines, int $at, string $text, int $marker): ?int
    {
        if (!DjotAttributeOpener::closes([DjotAttributeLines::untag($text)])) {
            return null;
        }
        $next = $at + 1;
        while (isset($lines[$next])) {
            $line = ltrim($lines[$next], " \t");
            $held = strlen($lines[$next]) - strlen($line) > $marker;
            if ($line !== '' && (!$held || !DjotAttributeOpener::closes([DjotAttributeLines::untag($line)]))) {
                if ($held && $line[0] !== '{' && $this->isBlockElementStart($line)) {
                    break;
                }

                return $next;
            }
            $next++;
        }
        if (!isset($lines[$next])) {
            return $next;
        }
        // The line has to stay the end of its source line.
        $lines[$at] .= DjotAttributeLines::BLOCK;
        $source = $this->sourceIndex($at);
        if (isset($this->sourceLines[$source])) {
            $this->sourceLines[$source] .= DjotAttributeLines::BLOCK;
        }

        return null;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param int $column
     */
    private function markerNoteEnd(array $lines, int $at, int $column): int
    {
        $end = $at + 1;
        $text = preg_match('/\]:[ \t]+[^ \t]/', substr($lines[$at], $column)) === 1;
        for ($k = $end; isset($lines[$k]); $k++) {
            if (IndentationHelper::isBlankLine($lines[$k])) {
                continue;
            }
            $lazy = $text && $end === $k && !$this->isBlockElementStart(ltrim($lines[$k], " \t"));
            if (strspn($lines[$k], " \t") <= $column && !$lazy) {
                break;
            }
            $end = $k + 1;
        }

        return $end;
    }

    /**
     * @param \Djot\Node\Node $parent Takes a line the block did not hold.
     * @param array<string> $lines
     * @param list<array{int, int, int}> $blocks
     */
    private function parseMarkerBlocks(Node $parent, array $lines, array $blocks): void
    {
        foreach ($blocks as [$from, $end, $column]) {
            $view = array_slice($lines, $from, $end - $from);
            $view[0] = str_repeat(' ', $column) . substr($view[0], $column);
            $rest = new DefinitionDescription();
            $this->parseBlocks($rest, $view, 0, array_map($this->sourceIndex(...), range($from, $end - 1)));
            foreach ($rest->getChildren() as $child) {
                $parent->appendChild($child);
            }
        }
    }
}
