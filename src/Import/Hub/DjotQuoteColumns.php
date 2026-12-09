<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Utility\IndentationHelper;

/**
 * carve-php#7111: djot.js measures a line's indentation from the line start, past any quote markers, so white space
 * before a continuation line's `>` deepens the content after it. The library drops that white space with the marker.
 *
 * @internal
 */
final class DjotQuoteColumns
{
    /**
     * The quote's lines with the white space before each later line's marker moved behind it, relative to the
     * opener's marker column. Stops at the first blank line, which ends the quote.
     *
     * @param array<string> $lines
     * @param int $start The opener, whose `>` sits at column 0.
     *
     * @return array<string>
     */
    public function shift(array $lines, int $start): array
    {
        $count = count($lines);
        for ($i = $start + 1; $i < $count && !IndentationHelper::isBlankLine($lines[$i]); $i++) {
            $lead = strspn($lines[$i], " \t");
            if ($lead > 0 && preg_match('/\G>[ \t](?=.)/', $lines[$i], $marker, 0, $lead) === 1) {
                $lines[$i] = $marker[0] . str_repeat(' ', $lead) . substr($lines[$i], $lead + 2);
            }
        }

        return $lines;
    }
}
