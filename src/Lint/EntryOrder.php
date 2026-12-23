<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\IncludeSite;

/**
 * C2-W-164: the entries of a lint record, and the parse findings of a format call, in source order.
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
    public function sort(array $entries): array
    {
        $entries = array_values($entries);
        foreach ($entries as $entry) {
            if (($entry->includedBy ?? []) !== []) {
                return $this->byKey($entries);
            }
        }

        return $this->byStart($entries);
    }

    /**
     * In one file the start alone decides, except among the entries that share it.
     *
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function byStart(array $entries): array
    {
        $starts = array_map(static fn (Diagnostic $entry): int => $entry->range->startOffset ?? PHP_INT_MAX, $entries);
        asort($starts, SORT_NUMERIC);
        $out = [];
        $alike = [];
        $last = null;
        foreach ($starts as $index => $start) {
            if ($start !== $last && $alike !== []) {
                array_push($out, ...(count($alike) === 1 ? $alike : $this->byKey($alike)));
                $alike = [];
            }
            $alike[] = $entries[$index];
            $last = $start;
        }

        return [...$out, ...$this->byKey($alike)];
    }

    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function byKey(array $entries): array
    {
        $keys = array_map($this->starts(...), $entries);
        $order = array_keys($entries);
        usort($order, fn (int $a, int $b): int => $this->compare($entries[$a], $keys[$a], $entries[$b], $keys[$b])
            ?: $a <=> $b);

        return array_map(static fn (int $index): Diagnostic => $entries[$index], $order);
    }

    /**
     * C2-X-032: a claimed extension node holds its source in its fallback and in its slots, so a finding of that source
     * repeats with another path; the first one stands.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function distinct(array $entries): array
    {
        $seen = [];
        $out = [];
        foreach ($entries as $entry) {
            $key = implode("\0", [
                $entry->code->value,
                $entry->severity->value,
                $entry->channel->value,
                $entry->message,
                $entry->range->startOffset ?? '',
                $entry->range->endOffset ?? '',
            ]);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * The start of each include site from the input inward, then the entry's own start; an entry without a range
     * comes after the ranged entries of its file.
     *
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     *
     * @return array<int>
     */
    private function starts(Diagnostic $entry): array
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
    private function compare(Diagnostic $a, array $aStarts, Diagnostic $b, array $bStarts): int
    {
        $shared = min(count($aStarts), count($bStarts));
        for ($i = 0; $i < $shared; $i++) {
            if ($aStarts[$i] !== $bStarts[$i]) {
                return $aStarts[$i] <=> $bStarts[$i];
            }
        }

        return count($aStarts) <=> count($bStarts)
            ?: strcmp($a->code->value, $b->code->value) <=> 0
            ?: ($a->range->endOffset ?? 0) <=> ($b->range->endOffset ?? 0);
    }
}
