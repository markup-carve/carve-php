<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * The sibling pairings of both revisions of one list, the order the merged list takes, and the insertions per gap.
 *
 * @internal
 */
final class SequencePlan
{
    private const LIST_EDGE = -1;

    /**
     * @var array<int, int>
     */
    public readonly array $oursMatches;

    /**
     * @var array<int, int>
     */
    public readonly array $theirsMatches;

    /**
     * @var array<int, array<null|bool|int|float|string|array<mixed>|\stdClass>> Insertions of ours by base gap.
     */
    public readonly array $oursGaps;

    /**
     * @var array<int, array<null|bool|int|float|string|array<mixed>|\stdClass>>
     */
    public readonly array $theirsGaps;

    /**
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $base
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $ours
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $theirs
     */
    public function __construct(private readonly array $base, private readonly array $ours, private readonly array $theirs)
    {
        $this->oursMatches = SiblingMatch::of($base, $ours);
        $this->theirsMatches = SiblingMatch::of($base, $theirs);
        $this->oursGaps = self::additions($ours, $this->oursMatches, count($base));
        $this->theirsGaps = self::additions($theirs, $this->theirsMatches, count($base));
    }

    /**
     * Both revisions reorder the siblings they share, and differently.
     */
    public function orderConflict(): bool
    {
        $common = array_keys(array_intersect_key($this->oursMatches, $this->theirsMatches));
        sort($common);
        $shared = array_flip($common);
        $oursOrder = array_values(array_filter(self::orderOf($this->oursMatches), static fn (int $i): bool => isset($shared[$i])));
        $theirsOrder = array_values(array_filter(self::orderOf($this->theirsMatches), static fn (int $i): bool => isset($shared[$i])));

        return $oursOrder !== $common && $theirsOrder !== $common && $oursOrder !== $theirsOrder;
    }

    /**
     * @return array<int> Base indexes deleted opposite a move.
     */
    public function deletedMoves(): array
    {
        return array_values(array_unique([
            ...self::deletedMovesIn($this->oursMatches, $this->theirsMatches),
            ...self::deletedMovesIn($this->theirsMatches, $this->oursMatches),
        ]));
    }

    public function ambiguousDeletedMove(int $index): bool
    {
        $gaps = isset($this->oursMatches[$index]) ? $this->theirsGaps : $this->oursGaps;

        return ($gaps[$index] ?? []) !== [] || ($gaps[$index + 1] ?? []) !== [];
    }

    /**
     * A deleted sibling participates in a move when it crosses another paired
     * base sibling. Both sides of a swap count as moved candidates.
     *
     * @param array<int, int> $moving
     * @param array<int, int> $deleting
     *
     * @return array<int>
     */
    private static function deletedMovesIn(array $moving, array $deleting): array
    {
        $order = self::orderOf($moving);
        if (self::monotone($order)) {
            return [];
        }
        $forward = self::increasingLengths($order);
        $backward = self::increasingLengths(array_map(static fn (int $value): int => -$value, array_reverse($order)));
        $longest = max(0, ...$forward);
        $count = count($order);
        $inLongest = [];
        $rankCounts = [];
        foreach ($order as $at => $index) {
            $inLongest[$at] = $forward[$at] + $backward[$count - $at - 1] - 1 === $longest;
            if ($inLongest[$at]) {
                $rankCounts[$forward[$at]] = ($rankCounts[$forward[$at]] ?? 0) + 1;
            }
        }
        $result = [];
        foreach ($order as $at => $index) {
            $ambiguousRank = ($rankCounts[$forward[$at]] ?? 0) > 1;
            if (!isset($deleting[$index]) && (!$inLongest[$at] || $ambiguousRank)) {
                $result[] = $index;
            }
        }

        return $result;
    }

    /**
     * Longest increasing subsequence ending at each position.
     *
     * @param array<int> $order
     *
     * @return array<int>
     */
    private static function increasingLengths(array $order): array
    {
        $tails = [];
        $lengths = [];
        foreach ($order as $value) {
            $low = 0;
            $high = count($tails);
            while ($low < $high) {
                $mid = intdiv($low + $high, 2);
                if ($tails[$mid] < $value) {
                    $low = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
            $tails[$low] = $value;
            $lengths[] = $low + 1;
        }

        return $lengths;
    }

    /**
     * Base gaps of insertions whose anchors the other side separates by a move (C2-T-064), ascending.
     *
     * @return array<int>
     */
    public function displacedGaps(): array
    {
        $gaps = array_unique([
            ...$this->displaced($this->ours, $this->oursMatches, $this->theirsMatches),
            ...$this->displaced($this->theirs, $this->theirsMatches, $this->oursMatches),
        ]);
        sort($gaps);

        return $gaps;
    }

    /**
     * Anchors are the nearest base siblings both revisions keep, or the list edge; a moving other side must keep
     * them adjacent.
     *
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $revision
     * @param array<int, int> $matches
     * @param array<int, int> $other
     *
     * @return array<int>
     */
    private function displaced(array $revision, array $matches, array $other): array
    {
        $otherOrder = self::orderOf($other);
        if (self::monotone($otherOrder)) {
            return [];
        }
        $common = array_values(array_filter($otherOrder, static fn (int $index): bool => isset($matches[$index])));
        $follower = [self::LIST_EDGE => $common[0] ?? self::LIST_EDGE];
        foreach ($common as $at => $index) {
            $follower[$index] = $common[$at + 1] ?? self::LIST_EDGE;
        }
        $reverse = array_flip($matches);
        $baseLength = count($this->base);
        $displaced = [];
        $pending = [];
        $anchor = self::LIST_EDGE;
        $gap = 0;
        foreach (array_keys($revision) as $at) {
            $matched = $reverse[$at] ?? null;
            if ($matched === null) {
                $pending[] = $gap;

                continue;
            }
            $gap = min($matched + 1, $baseLength);
            if (!isset($other[$matched])) {
                continue;
            }
            if ($follower[$anchor] !== $matched) {
                array_push($displaced, ...$pending);
            }
            $pending = [];
            $anchor = $matched;
        }
        if ($follower[$anchor] !== self::LIST_EDGE) {
            array_push($displaced, ...$pending);
        }

        return $displaced;
    }

    /**
     * The base indexes in merged order: the reordering side's order, then the siblings it dropped.
     *
     * @return array<int>
     */
    public function order(): array
    {
        $oursOrder = self::orderOf($this->oursMatches);
        $chosen = self::monotone($oursOrder) ? self::orderOf($this->theirsMatches) : $oursOrder;
        $taken = array_flip($chosen);
        $order = $chosen;
        foreach (array_keys($this->base) as $at) {
            if (!isset($taken[$at])) {
                $order[] = $at;
            }
        }

        return $order;
    }

    /**
     * @param array<int, int> $matches
     *
     * @return array<int> The base indexes in revision order.
     */
    private static function orderOf(array $matches): array
    {
        asort($matches);

        return array_keys($matches);
    }

    /**
     * @param array<int> $order
     */
    private static function monotone(array $order): bool
    {
        $count = count($order);
        for ($at = 1; $at < $count; $at++) {
            if ($order[$at - 1] >= $order[$at]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, null|bool|int|float|string|array<mixed>|\stdClass> $revision
     * @param array<int, int> $matches
     * @param int $baseLength
     *
     * @return array<int, array<null|bool|int|float|string|array<mixed>|\stdClass>>
     */
    private static function additions(array $revision, array $matches, int $baseLength): array
    {
        $reverse = array_flip($matches);
        $gaps = [];
        $gap = 0;
        foreach ($revision as $at => $value) {
            $matched = $reverse[$at] ?? null;
            if ($matched !== null) {
                $gap = min($matched + 1, $baseLength);

                continue;
            }
            $gaps[$gap][] = $value;
        }

        return $gaps;
    }
}
