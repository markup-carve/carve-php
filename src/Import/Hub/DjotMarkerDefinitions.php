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
    private string $blockMark = '';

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
        $column = $marker + 1 + strspn($lines[$at], " \t", $marker + 1);
        if ($column === strlen($lines[$at])) {
            $at++;
            $column = strspn($lines[$at] ?? '', " \t");
            if ($column <= $marker) {
                return null;
            }
        }
        $line = $lines[$at];
        $text = substr($line, $column);
        if (!str_starts_with($text, '{')) {
            $opens = str_starts_with($text, '[')
                && (preg_match('/\A\[\^[^\]]+\]:(?:[ \t]|\z)/', $text) === 1 || preg_match(self::REFERENCE_DEFINITION, $text) === 1);

            return $opens ? $at : null;
        }
        $lines[$at] = $text;
        $taken = DjotAttributeRun::at($lines, $at, fn (int $line): int => $this->textColumnOf($lines, $line))->taken;
        $lines[$at] = $line;

        return $taken ? $at : null;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     */
    private function markBlock(array &$lines, int $at): void
    {
        $lines[$at] .= $this->blockMark;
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
}
