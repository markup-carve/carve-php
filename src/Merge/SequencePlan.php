<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use MarkupCarve\Carve\Ast\NodeType;
use stdClass;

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
    public array $oursGaps;

    /**
     * @var array<int, array<int, Json>>
     */
    public array $theirsGaps;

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
     * For the Git driver, a gap followed by deletions replaces the run up to the next matched sibling.
     * Two runs can replace the same sibling even when they start at different gaps.
     *
     * @return array{int, \MarkupCarve\Carve\Merge\ConflictReason}|null
     */
    public function competingReplacement(JsonValue $json, bool $wrapped): ?array
    {
        if (!$this->oursGaps && !$this->theirsGaps) {
            return null;
        }
        $left = $right = null;
        foreach (array_keys($this->base) as $at) {
            $left = $this->replacementStart($at, $left, $this->oursMatches, $this->oursGaps);
            $right = $this->replacementStart($at, $right, $this->theirsMatches, $this->theirsGaps);
            if ($this->ambiguousInsertion($at, $left, $right)) {
                return [$at, ConflictReason::ConcurrentSequenceEdit];
            }
            if (isset($this->oursMatches[$at]) || isset($this->theirsMatches[$at]) || ($left === null && $right === null)) {
                continue;
            }
            if ($left === null || $right === null) {
                if (($left ?? $right) === $at && $this->lineBoundary($at)) {
                    return [$at, ConflictReason::DeleteEdit];
                }

                continue;
            }
            if ($left !== $right || ($at === $left && !$this->sharedReplacement($at, $json, $wrapped))) {
                return [$at, ConflictReason::BothChanged];
            }
        }

        return null;
    }

    private function ambiguousInsertion(int $at, ?int $left, ?int $right): bool
    {
        return ($left === $at && isset($this->theirsMatches[$at], $this->theirsGaps[$at + 1]))
            || ($right === $at && isset($this->oursMatches[$at], $this->oursGaps[$at + 1]));
    }

    private function coversRun(string $text, string $visible, bool $wrapped): bool
    {
        if ($visible === $text) {
            return true;
        }
        if ($wrapped) {
            return false;
        }
        // A subsequence of the original words can conceal an interior deletion.
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $at = 0;
        foreach (preg_split('/\s+/u', $visible, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            while (isset($words[$at]) && $words[$at] !== $word) {
                $at++;
            }
            if (!isset($words[$at])) {
                return true;
            }
            $at++;
        }

        return false;
    }

    private function lineBoundary(int $at): bool
    {
        $node = $this->base[$at];

        return $node instanceof stdClass && in_array($node->type ?? null, [NodeType::Text->value, NodeType::SoftBreak->value], true);
    }

    private function singleText(int $at): ?string
    {
        if (isset($this->base[$at + 1]) && !isset($this->oursMatches[$at + 1], $this->theirsMatches[$at + 1])) {
            return null;
        }
        $node = $this->base[$at];

        return $node instanceof stdClass && ($node->type ?? null) === NodeType::Text->value && is_string($node->value ?? null)
            ? $node->value : null;
    }

    private function possibleDeletion(stdClass $node, string $text, bool $wrapped): bool
    {
        if (($node->type ?? null) === NodeType::SoftBreak->value) {
            return $wrapped;
        }
        if (($node->type ?? null) !== NodeType::Text->value || !is_string($node->value ?? null)) {
            return false;
        }
        $fragment = trim($node->value);

        return $fragment !== '' && str_contains($text, $fragment);
    }

    /**
     * A folded replacement must account for the complete base run.
     *
     * @param array<int, Json> $items
     * @param \MarkupCarve\Carve\Merge\JsonValue $json
     */
    private function visibleText(array $items, JsonValue $json): string
    {
        $text = '';
        foreach ($items as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }
            if (($item->type ?? null) === NodeType::Text->value && is_string($item->value ?? null)) {
                $text .= $item->value;
            } elseif (($item->type ?? null) === NodeType::SoftBreak->value) {
                $text .= ' ';
            } else {
                $children = $json->member($item, 'children');
                if (is_array($children)) {
                    $text .= $this->visibleText(array_values($children), $json);
                }
            }
        }

        return $text;
    }

    private function sharedReplacement(int $at, JsonValue $json, bool $wrapped): bool
    {
        $ours = $this->oursGaps[$at];
        $theirs = $this->theirsGaps[$at];
        if (count($ours) === count($theirs)) {
            return $json->equal($ours, $theirs);
        }
        $text = $this->singleText($at);
        if ($text === null) {
            return false;
        }
        $keepOurs = count($ours) > count($theirs);
        [$short, $long] = $keepOurs ? [$theirs, $ours] : [$ours, $theirs];
        if (!$this->coversRun($text, $this->visibleText($short, $json), $wrapped)) {
            return false;
        }
        $matched = 0;
        foreach ($long as $item) {
            if ($matched < count($short) && $json->equal($short[$matched], $item)) {
                $matched++;
            } elseif ($item instanceof stdClass && $this->possibleDeletion($item, $text, $wrapped)) {
                return false;
            }
        }
        if ($matched !== count($short)) {
            return false;
        }
        if ($keepOurs) {
            unset($this->theirsGaps[$at]);
        } else {
            unset($this->oursGaps[$at]);
        }

        return true;
    }

    /**
     * @param int $at
     * @param int|null $start
     * @param array<int, int> $matches
     * @param array<int, array<int, Json>> $gaps
     */
    private function replacementStart(int $at, ?int $start, array $matches, array $gaps): ?int
    {
        if (isset($matches[$at])) {
            return null;
        }

        return isset($gaps[$at]) ? $at : $start;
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
     * @return array<int> Base indexes deleted opposite a move.
     */
    public function deletedMoves(): array
    {
        return array_values(array_unique([
            ...$this->deletedMovesIn($this->oursMatches, $this->theirsMatches),
            ...$this->deletedMovesIn($this->theirsMatches, $this->oursMatches),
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
    private function deletedMovesIn(array $moving, array $deleting): array
    {
        $order = $this->orderOf($moving);
        if ($this->monotone($order)) {
            return [];
        }
        $forward = $this->increasingLengths($order);
        $backward = $this->increasingLengths(array_map(static fn (int $value): int => -$value, array_reverse($order)));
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
    private function increasingLengths(array $order): array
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
