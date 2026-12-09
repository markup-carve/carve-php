<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\IncludeSite;

/**
 * C2-W-164: the entries of a lint record in source order.
 *
 * @internal
 */
final class EntryOrder
{
    /**
     * Entries alike in every key keep their order.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function sort(array $entries): array
    {
        $entries = array_values($entries);
        $keys = array_map(self::starts(...), $entries);
        $order = array_keys($entries);
        usort($order, static fn (int $a, int $b): int => self::compare($entries[$a], $keys[$a], $entries[$b], $keys[$b])
            ?: $a <=> $b);

        return array_map(static fn (int $index): Diagnostic => $entries[$index], $order);
    }

    /**
     * The start of each include site from the input inward, then the entry's own start; an entry without a range
     * comes after the ranged entries of its file.
     *
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     *
     * @return array<int>
     */
    private static function starts(Diagnostic $entry): array
    {
        $starts = array_map(
            static fn (IncludeSite $site): int => $site->range->startOffset ?? PHP_INT_MAX,
            $entry->includedBy ?? [],
        );
        $starts[] = $entry->range->startOffset ?? PHP_INT_MAX;

        return $starts;
    }

    /**
     * A key that is the beginning of another sorts first, so an include's own entries come before the entries of the
     * file it reads; equal keys follow the code, then the end of the range.
     *
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $a
     * @param array<int> $aStarts
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $b
     * @param array<int> $bStarts
     *
     * @return int
     */
    private static function compare(Diagnostic $a, array $aStarts, Diagnostic $b, array $bStarts): int
    {
        $shared = min(count($aStarts), count($bStarts));
        for ($i = 0; $i < $shared; $i++) {
            if ($aStarts[$i] !== $bStarts[$i]) {
                return $aStarts[$i] <=> $bStarts[$i];
            }
        }

        return count($aStarts) <=> count($bStarts)
            ?: strcmp($a->code, $b->code) <=> 0
            ?: ($a->range->endOffset ?? 0) <=> ($b->range->endOffset ?? 0);
    }
}
