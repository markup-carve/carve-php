<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Utility\IndentationHelper;

/**
 * carve-php#7111: djot.js measures a line's indentation from the line start, past any quote markers, so a later quote
 * line whose `>` sits right of the opener's deepens the content after it, and one left of it makes it shallower. The
 * library reads every line's content from its own marker on.
 *
 * @internal
 */
final class DjotQuoteColumns
{
    /**
     * @param array<string> $sourceLines The document lines.
     */
    public function __construct(private array $sourceLines)
    {
    }

    /**
     * The quote's lines with each line's content moved to its source column, counted from the leftmost marker of the
     * quote. Stops at the first blank line, which ends the quote.
     *
     * @param array<string> $lines
     * @param int $start The opener, whose `>` sits at column 0.
     * @param array<int, int>|null $lineMap
     *
     * @return array<string>
     */
    public function shift(array $lines, int $start, ?array $lineMap): array
    {
        $count = count($lines);
        $sourced = [];
        $leads = [];
        for ($end = $start; $end < $count && !IndentationHelper::isBlankLine($lines[$end]); $end++) {
            $lead = strspn($lines[$end], " \t");
            if (preg_match('/\G>[ \t]/', $lines[$end], $marker, 0, $lead) === 1) {
                $sourced[$end] = $this->markerColumn($lines, $end, $lineMap);
                $leads[$end] = $end === $start ? 0 : $lead;
            }
        }
        if (!isset($leads[$start])) {
            return $lines;
        }
        // Without every source column, each line's own lead stands for its offset from the opener.
        $columns = in_array(null, $sourced, true) ? $leads : $sourced;
        $left = min($columns);
        $lazy = str_repeat(' ', $columns[$start] - $left);
        for ($i = $start; $i < $end; $i++) {
            $lines[$i] = isset($columns[$i]) ? $this->moved($lines[$i], $columns[$i] - $left) : $lazy . $lines[$i];
        }

        return $lines;
    }

    /**
     * The line as `>`, its delimiter, and its content `$offset` columns further right.
     */
    private function moved(string $line, int $offset): string
    {
        $lead = strspn($line, " \t");

        return substr($line, $lead, 2) . str_repeat(' ', $offset) . substr($line, $lead + 2);
    }

    /**
     * The source column of the line's `>`, null where the line is not the tail of its source line.
     *
     * @param array<string> $lines
     * @param int $at
     * @param array<int, int>|null $lineMap
     */
    private function markerColumn(array $lines, int $at, ?array $lineMap): ?int
    {
        $raw = $this->sourceLines[$lineMap === null ? $at : ($lineMap[$at] ?? -1)] ?? null;
        $text = ltrim($lines[$at], " \t");
        if ($raw === null || !str_ends_with(strtr($raw, "\t", ' '), strtr($text, "\t", ' '))) {
            return null;
        }

        return strlen($raw) - strlen($text);
    }
}
