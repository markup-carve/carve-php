<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The shortest edit script between two runs of codes (Myers, "An O(ND) Difference Algorithm"), bounded in its work.
 *
 * @internal
 */
final class AlignedRuns
{
    /**
     * The edits searched at most. The search keeps one row for each.
     *
     * @var int
     */
    private const MAX_EDITS = 600;

    /**
     * The codes times edits searched at most, so that a long run with many edits stays linear.
     *
     * @var int
     */
    private const MAX_WORK = 8_000_000;

    /**
     * For each code of `$from`, the place of the code of `$to` it is aligned with, or -1. Null past the bounds.
     *
     * @param array<int, int> $from
     * @param array<int, int> $to
     *
     * @return array<int, int>|null
     */
    public function targets(array $from, array $to): ?array
    {
        $fromLength = count($from);
        $toLength = count($to);
        $targets = $from === [] ? [] : array_fill(0, $fromLength, -1);
        $shorter = min($fromLength, $toLength);
        $start = 0;
        while ($start < $shorter && $from[$start] === $to[$start]) {
            $targets[$start] = $start;
            $start++;
        }
        $end = 0;
        while ($end < $shorter - $start && $from[$fromLength - 1 - $end] === $to[$toLength - 1 - $end]) {
            $end++;
            $targets[$fromLength - $end] = $toLength - $end;
        }
        $width = $fromLength - $start - $end;
        $height = $toLength - $start - $end;
        $rows = $this->rows($from, $to, $start, $width, $height);

        return $rows === null ? null : $this->withoutGaps($from, $this->traced($rows, $width, $height, $start, $targets));
    }

    /**
     * Moves each run of unaligned codes as far back as equal codes allow: of equal characters, a line end takes the last.
     *
     * @param array<int, int> $from
     * @param array<int, int> $targets
     *
     * @return array<int, int>
     */
    private function withoutGaps(array $from, array $targets): array
    {
        // The unaligned run directly before `$place` starts at `$gap`.
        $gap = 0;
        for ($place = 0, $count = count($from); $place < $count; $place++) {
            if ($targets[$place] < 0) {
                continue;
            }
            // A code below zero is a mark, not a character.
            if ($gap < $place && $from[$gap] === $from[$place] && $from[$gap] >= 0) {
                $targets[$gap++] = $targets[$place];
                $targets[$place] = -1;
            } else {
                $gap = $place + 1;
            }
        }

        return $targets;
    }

    /**
     * The furthest place on each diagonal after each number of edits, up to the first that reaches both ends.
     *
     * @param array<int, int> $from
     * @param array<int, int> $to
     * @param int $start
     * @param int $width
     * @param int $height
     *
     * @return array<int, array<int, int>>|null
     */
    private function rows(array $from, array $to, int $start, int $width, int $height): ?array
    {
        $limit = min(self::MAX_EDITS, $width + $height, intdiv(self::MAX_WORK, $width + $height + 1));
        // Each code that one run has more of takes an edit.
        if (abs($width - $height) > $limit) {
            return null;
        }
        $rows = [];
        $last = [];
        for ($edits = 0; $edits <= $limit; $edits++) {
            $row = [];
            for ($diagonal = -$edits; $diagonal <= $edits; $diagonal += 2) {
                $x = $edits === 0 ? 0 : $this->furthest($last, $edits, $diagonal);
                while ($x < $width && $x - $diagonal < $height && $from[$start + $x] === $to[$start + $x - $diagonal]) {
                    $x++;
                }
                $row[$diagonal] = $x;
                if ($diagonal === $width - $height && $x >= $width) {
                    $rows[] = $row;

                    return $rows;
                }
            }
            $rows[] = $row;
            $last = $row;
        }

        return null;
    }

    /**
     * Whether the script reaches `$diagonal` with its edit number `$edits` by an insertion.
     *
     * @param array<int, int> $last The row of the edit before.
     * @param int $edits
     * @param int $diagonal
     */
    private function inserts(array $last, int $edits, int $diagonal): bool
    {
        return $diagonal === -$edits || ($diagonal !== $edits && $last[$diagonal - 1] < $last[$diagonal + 1]);
    }

    /**
     * @param array<int, int> $last
     * @param int $edits
     * @param int $diagonal
     */
    private function furthest(array $last, int $edits, int $diagonal): int
    {
        return $this->inserts($last, $edits, $diagonal) ? $last[$diagonal + 1] : $last[$diagonal - 1] + 1;
    }

    /**
     * @param array<int, array<int, int>> $rows
     * @param int $width
     * @param int $height
     * @param int $start
     * @param array<int, int> $targets
     *
     * @return array<int, int>
     */
    private function traced(array $rows, int $width, int $height, int $start, array $targets): array
    {
        $x = $width;
        $y = $height;
        for ($edits = count($rows) - 1; $edits >= 0; $edits--) {
            $diagonal = $x - $y;
            $before = $edits === 0 ? 0 : $this->furthest($rows[$edits - 1], $edits, $diagonal);
            while ($x > $before) {
                $x--;
                $targets[$start + $x] = $start + $x - $diagonal;
            }
            if ($edits === 0) {
                break;
            }
            $y = $x - $diagonal;
            if ($this->inserts($rows[$edits - 1], $edits, $diagonal)) {
                $y--;
            } else {
                $x--;
            }
        }

        return $targets;
    }
}
