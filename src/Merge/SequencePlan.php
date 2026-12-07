<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * The sibling pairings of both revisions of one list, the order the merged list takes, and the insertions per gap.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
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
     * @var array<int, array<int, Json>> Insertions of ours by base gap.
     */
    public readonly array $oursGaps;

    /**
     * @var array<int, array<int, Json>>
     */
    public readonly array $theirsGaps;

    /**
     * @param \MarkupCarve\Carve\Merge\JsonValue $json
     * @param array<int, Json> $base
     * @param array<int, Json> $ours
     * @param array<int, Json> $theirs
     */
    public function __construct(JsonValue $json, private readonly array $base, private readonly array $ours, private readonly array $theirs)
    {
        $this->oursMatches = (new SiblingMatch($json, $base, $ours))->matches();
        $this->theirsMatches = (new SiblingMatch($json, $base, $theirs))->matches();
        $this->oursGaps = $this->additions($ours, $this->oursMatches, count($base));
        $this->theirsGaps = $this->additions($theirs, $this->theirsMatches, count($base));
    }

    /**
     * Both revisions reorder the siblings they share, and differently.
     */
    public function orderConflict(): bool
    {
        $common = array_keys(array_intersect_key($this->oursMatches, $this->theirsMatches));
        sort($common);
        $shared = array_flip($common);
        $oursOrder = array_values(array_filter($this->orderOf($this->oursMatches), static fn (int $i): bool => isset($shared[$i])));
        $theirsOrder = array_values(array_filter($this->orderOf($this->theirsMatches), static fn (int $i): bool => isset($shared[$i])));

        return $oursOrder !== $common && $theirsOrder !== $common && $oursOrder !== $theirsOrder;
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
     * @param array<int, Json> $revision
     * @param array<int, int> $matches
     * @param array<int, int> $other
     *
     * @return array<int>
     */
    private function displaced(array $revision, array $matches, array $other): array
    {
        $otherOrder = $this->orderOf($other);
        if ($this->monotone($otherOrder)) {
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
        $oursOrder = $this->orderOf($this->oursMatches);
        $chosen = $this->monotone($oursOrder) ? $this->orderOf($this->theirsMatches) : $oursOrder;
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
    private function orderOf(array $matches): array
    {
        asort($matches);

        return array_keys($matches);
    }

    /**
     * @param array<int> $order
     */
    private function monotone(array $order): bool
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
     * @param array<int, Json> $revision
     * @param array<int, int> $matches
     * @param int $baseLength
     *
     * @return array<int, array<int, Json>>
     */
    private function additions(array $revision, array $matches, int $baseLength): array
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
