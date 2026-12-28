<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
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
     * @param \Closure(string): bool $opensBlock Whether a line opens a block, which no quote takes as a lazy line.
     * @param \MarkupCarve\Carve\Import\Hub\DjotOpenRun $run
     */
    public function __construct(private array $sourceLines, private Closure $opensBlock, private DjotOpenRun $run)
    {
    }

    /**
     * The lines the quote can reach, from the opener on, with each line's content moved to its source column counted
     * from the leftmost marker. Null where no line moves. Only the quote's own lines are copied: a document holds
     * many quotes.
     *
     * @param array<string> $lines
     * @param int $start The opener, whose `>` sits at column 0.
     * @param array<int, int>|null $lineMap
     *
     * @return array<string>|null
     */
    public function shift(array $lines, int $start, ?array $lineMap): ?array
    {
        $sourced = [];
        $leads = [];
        $count = count($lines);
        for ($end = $start; $end < $count && !IndentationHelper::isBlankLine($lines[$end]); $end++) {
            $lead = strspn($lines[$end], " \t");
            if (preg_match('/\G>[ \t]/', $lines[$end], $marker, 0, $lead) === 1) {
                $sourced[$end] = $this->markerColumn($lines, $end, $lineMap);
                $leads[$end] = $end === $start ? 0 : $lead;
                $this->run->read(substr($lines[$end], $lead + 2));
            } elseif (str_starts_with(ltrim($lines[$end], " \t"), '>')) {
                $this->run->read('');
            } elseif (
                $this->run->endsInGroup() || ($this->opensBlock)($lines[$end]) || $this->opensCompletedAttribute($lines, $end)
            ) {
                break;
            }
        }
        if (!isset($leads[$start])) {
            return null;
        }
        // Without every source column, each line's own lead stands for its offset from the opener.
        $columns = in_array(null, $sourced, true) ? $leads : $sourced;
        $left = min($columns);
        $quote = array_slice($lines, $start, $end - $start);
        $moved = false;
        $lazy = str_repeat(' ', $columns[$start] - $left);
        foreach ($quote as $at => $line) {
            $shifted = isset($columns[$start + $at])
                ? $this->moved($line, $columns[$start + $at] - $left)
                : $lazy . $line;
            $moved = $moved || $shifted !== $line;
            $quote[$at] = $shifted;
        }

        return $moved || $end < $count ? $quote : null;
    }

    /**
     * A complete attribute run starts a block outside the quote.
     *
     * @param array<string> $lines
     * @param int $at
     */
    private function opensCompletedAttribute(array $lines, int $at): bool
    {
        $first = ltrim($lines[$at], " \t");
        if (!DjotAttributeOpener::opens($first)) {
            return false;
        }
        $run = [$first];
        for ($next = $at + 1, $count = count($lines); $next < $count; $next++) {
            if (IndentationHelper::isBlankLine($lines[$next]) || str_starts_with(ltrim($lines[$next], " \t"), '>')) {
                break;
            }
            $run[] = ltrim($lines[$next], " \t");
            if (DjotAttributeOpener::closes($run)) {
                return true;
            }
        }

        return false;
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
