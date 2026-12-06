<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * Pairs the siblings of two node lists by semantic key (C2-T-073): host ids and keys unique on both sides anchor,
 * duplicate runs pair in order where they cross no anchor, and nothing ambiguous is guessed.
 *
 * @internal
 */
final class SiblingMatcher
{
    /**
     * @var array<string, int>
     */
    private array $oldCounts;

    /**
     * @var array<string, int>
     */
    private array $newCounts;

    /**
     * @param array<int, string> $oldKeys
     * @param array<int, string> $newKeys
     */
    public function __construct(private readonly array $oldKeys, private readonly array $newKeys)
    {
        $this->oldCounts = array_count_values($oldKeys);
        $this->newCounts = array_count_values($newKeys);
    }

    /**
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Pairing> Ordered by the later index.
     */
    public function match(): array
    {
        $shifted = $this->singleShift();
        if ($shifted !== null) {
            return $shifted;
        }
        $oldIndex = array_flip($this->oldKeys);
        $anchors = [];
        foreach ($this->newKeys as $next => $key) {
            if ($this->unique($key) && isset($oldIndex[$key])) {
                $anchors[] = new Pairing($oldIndex[$key], $next, str_starts_with($key, 'id:'));
            }
        }
        $duplicates = $this->pairedDuplicates($anchors);
        $byNext = [];
        foreach ($duplicates as $pairing) {
            $byNext[$pairing->next] = true;
        }
        $matches = [...$anchors, ...$duplicates];
        foreach ($this->newKeys as $next => $key) {
            if (!$this->unique($key) && !isset($byNext[$next]) && ($this->oldKeys[$next] ?? null) === $key) {
                $matches[] = new Pairing($next, $next, false, true);
            }
        }
        usort($matches, static fn (Pairing $a, Pairing $b): int => $a->next <=> $b->next);

        return $matches;
    }

    /**
     * The later indexes of the key-unique pairings outside the longest order-preserving run; that run prefers
     * siblings that kept their index.
     *
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Pairing> $matches Ordered by the later index.
     *
     * @return array<int, true>
     */
    public static function moving(array $matches): array
    {
        $unique = array_values(array_filter($matches, static fn (Pairing $pairing): bool => !$pairing->duplicate));
        $width = 1;
        foreach ($unique as $pairing) {
            $width = max($width, $pairing->old + 2);
        }
        $run = new StableRun($width);
        foreach ($unique as $index => $pairing) {
            $run->add($index, $pairing->old, $pairing->old === $pairing->next);
        }
        $stable = $run->members();
        $moving = [];
        foreach ($unique as $index => $pairing) {
            if (!isset($stable[$index])) {
                $moving[$pairing->next] = true;
            }
        }

        return $moving;
    }

    private function unique(string $key): bool
    {
        return ($this->oldCounts[$key] ?? 0) === 1 && ($this->newCounts[$key] ?? 0) === 1;
    }

    /**
     * One inserted or removed sibling and every other key in order: all pair as duplicates, so none counts as a move.
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Pairing>|null
     */
    private function singleShift(): ?array
    {
        $delta = count($this->newKeys) - count($this->oldKeys);
        if (abs($delta) !== 1) {
            return null;
        }
        $matches = [];
        $old = 0;
        $next = 0;
        $skipped = false;
        $oldCount = count($this->oldKeys);
        $newCount = count($this->newKeys);
        while ($old < $oldCount && $next < $newCount) {
            if ($this->oldKeys[$old] === $this->newKeys[$next]) {
                $matches[] = new Pairing($old, $next, str_starts_with($this->oldKeys[$old], 'id:'), true);
                $old++;
                $next++;
            } elseif ($skipped) {
                return null;
            } else {
                $delta > 0 ? $next++ : $old++;
                $skipped = true;
            }
        }

        return $matches;
    }

    /**
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Pairing> $anchors
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Pairing>
     */
    private function pairedDuplicates(array $anchors): array
    {
        $oldPositions = self::positions($this->oldKeys);
        $newPositions = self::positions($this->newKeys);
        $candidates = [];
        foreach ($this->oldCounts as $key => $count) {
            if ($count < 2 || $count !== ($this->newCounts[$key] ?? 0)) {
                continue;
            }
            foreach ($oldPositions[$key] as $index => $old) {
                $candidates[] = new Pairing($old, $newPositions[$key][$index], false, true);
            }
        }

        return self::nonCrossing($candidates, $anchors);
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<string, array<int, int>>
     */
    private static function positions(array $keys): array
    {
        $found = [];
        foreach ($keys as $index => $key) {
            $found[$key][] = $index;
        }

        return $found;
    }

    /**
     * The duplicate candidates that cross no other candidate or anchor.
     *
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Pairing> $candidates
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Pairing> $anchors
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Pairing>
     */
    private static function nonCrossing(array $candidates, array $anchors): array
    {
        $ordered = [...$candidates, ...$anchors];
        usort($ordered, static fn (Pairing $a, Pairing $b): int => $a->old <=> $b->old);
        $count = count($ordered);
        $prefix = [];
        $suffix = [];
        $high = -1;
        foreach ($ordered as $index => $pairing) {
            $high = max($high, $pairing->next);
            $prefix[$index] = $high;
        }
        $low = PHP_INT_MAX;
        for ($index = $count - 1; $index >= 0; $index--) {
            $low = min($low, $ordered[$index]->next);
            $suffix[$index] = $low;
        }
        $kept = [];
        foreach ($ordered as $index => $pairing) {
            if (
                $pairing->duplicate
                && ($prefix[$index - 1] ?? -1) < $pairing->next
                && ($suffix[$index + 1] ?? PHP_INT_MAX) > $pairing->next
            ) {
                $kept[] = $pairing;
            }
        }

        return $kept;
    }
}
