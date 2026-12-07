<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * Pairs the siblings of a base list with those of one revision: shared host ids first, then signatures unique on both
 * sides, then one repeated signature between unique anchors, then equal-sized runs between anchors.
 *
 * @internal
 */
final class SiblingMatch
{
    /**
     * @var array<int, int> Base index to revision index.
     */
    private array $matches = [];

    /**
     * @var array<int, true> Revision indexes already paired.
     */
    private array $used = [];

    /**
     * @var array<string, array<int>> Unpaired revision indexes by signature.
     */
    private array $signatures = [];

    /**
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $base
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $revision
     */
    private function __construct(private readonly array $base, private readonly array $revision)
    {
    }

    /**
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $base
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $revision
     *
     * @return array<int, int> Base index to revision index.
     */
    public static function of(array $base, array $revision): array
    {
        $match = new self($base, $revision);
        $match->byIdentity();
        $match->bySignature();
        $match->anchoredDuplicates();
        $match->betweenAnchors();

        return $match->matches;
    }

    private function pair(int $base, int $revision): void
    {
        $this->matches[$base] = $revision;
        $this->used[$revision] = true;
    }

    private function byIdentity(): void
    {
        $byId = [];
        foreach ($this->revision as $at => $value) {
            $key = JsonValue::id($value);
            if ($key !== null) {
                $byId[$key] = $at;
            }
        }
        foreach ($this->base as $at => $value) {
            $key = JsonValue::id($value);
            if ($key !== null && isset($byId[$key])) {
                $this->pair($at, $byId[$key]);
            }
        }
    }

    private function bySignature(): void
    {
        foreach ($this->revision as $at => $value) {
            if (!isset($this->used[$at])) {
                $this->signatures[JsonValue::signature($value)][] = $at;
            }
        }
        $baseCounts = JsonValue::signatureCounts($this->base);
        foreach ($this->base as $at => $value) {
            if (isset($this->matches[$at])) {
                continue;
            }
            $key = JsonValue::signature($value);
            $indexes = $this->signatures[$key] ?? [];
            if (($baseCounts[$key] ?? 0) === 1 && count($indexes) === 1 && !isset($this->used[$indexes[0]])) {
                $this->pair($at, $indexes[0]);
            }
        }
    }

    /**
     * Use neighboring unique anchors to identify one surviving repeated sibling.
     */
    private function anchoredDuplicates(): void
    {
        [$left, $right] = $this->neighborAnchors();
        $candidates = [];
        foreach ($this->base as $at => $value) {
            if (isset($this->matches[$at])) {
                continue;
            }
            $indexes = $this->signatures[JsonValue::signature($value)] ?? [];
            if (count($indexes) !== 1 || isset($this->used[$indexes[0]])) {
                continue;
            }
            $revisionAt = $indexes[0];
            if ($left[$at] < $revisionAt && $right[$at] > $revisionAt) {
                $candidates[$revisionAt][] = $at;
            }
        }
        foreach ($candidates as $revisionAt => $group) {
            if (count($group) === 1) {
                $this->pair($group[0], $revisionAt);
            }
        }
    }

    /**
     * @return array{array<int, int>, array<int, int>} The nearest paired revision index before and after each base index.
     */
    private function neighborAnchors(): array
    {
        $left = [];
        $right = [];
        $anchor = -1;
        $count = count($this->base);
        for ($at = 0; $at < $count; $at++) {
            $left[$at] = $anchor;
            $anchor = $this->matches[$at] ?? $anchor;
        }
        $anchor = count($this->revision);
        for ($at = $count - 1; $at >= 0; $at--) {
            $right[$at] = $anchor;
            $anchor = $this->matches[$at] ?? $anchor;
        }

        return [$left, $right];
    }

    /**
     * Remaining equal-sized runs between anchors have one monotone pairing.
     */
    private function betweenAnchors(): void
    {
        $sorted = $this->matches;
        ksort($sorted);
        $anchors = [[-1, -1]];
        foreach ($sorted as $base => $revision) {
            $anchors[] = [$base, $revision];
        }
        $anchors[] = [count($this->base), count($this->revision)];
        $total = count($anchors);
        for ($at = 1; $at < $total; $at++) {
            [$startBase, $startRevision] = $anchors[$at - 1];
            [$endBase, $endRevision] = $anchors[$at];
            $left = $endBase - $startBase - 1;
            if ($left !== $endRevision - $startRevision - 1) {
                continue;
            }
            for ($offset = 1; $offset <= $left; $offset++) {
                $baseAt = $startBase + $offset;
                $revisionAt = $startRevision + $offset;
                $baseId = JsonValue::id($this->base[$baseAt]);
                $revisionId = JsonValue::id($this->revision[$revisionAt]);
                if ($baseId !== null && $revisionId !== null && $baseId !== $revisionId) {
                    continue;
                }
                if (!isset($this->matches[$baseAt]) && !isset($this->used[$revisionAt])) {
                    $this->pair($baseAt, $revisionAt);
                }
            }
        }
    }
}
