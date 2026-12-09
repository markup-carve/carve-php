<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * C2-H-220, C2-H-221: the anchors of a longest common subsequence of two lists of interned items, earliest old index
 * first, then earliest new index, within the pair budget.
 *
 * @internal
 */
final readonly class LcsAnchors
{
    /**
     * C2-H-220: the most old by new item pairs between the common leading and trailing runs that are aligned.
     *
     * @var int
     */
    public const PAIR_BUDGET = 4_000_000;

    /**
     * Two direction bits per cell, so one 32-bit word holds this many cells of a row, on any PHP integer width.
     *
     * @var int
     */
    private const WORD_CELLS = 16;

    /**
     * The lengths of the common leading run and of the common trailing run of what is left.
     *
     * @param list<int> $a Item ids; equal items share an id.
     * @param list<int> $b
     *
     * @return array{int, int}
     */
    public function runs(array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        $head = 0;
        while ($head < $m && $head < $n && $a[$head] === $b[$head]) {
            $head++;
        }
        $tail = 0;
        while ($tail < $m - $head && $tail < $n - $head && $a[$m - $tail - 1] === $b[$n - $tail - 1]) {
            $tail++;
        }

        return [$head, $tail];
    }

    /**
     * The anchors over both whole lists, or null when the items between the common runs exceed the pair budget.
     *
     * @param list<int> $a
     * @param list<int> $b
     * @param int|null $head The common leading run, from `runs()`.
     * @param int|null $tail The common trailing run, from `runs()`.
     *
     * @return list<array{int, int}>|null
     */
    public function of(array $a, array $b, ?int $head = null, ?int $tail = null): ?array
    {
        if ($head === null || $tail === null) {
            [$head, $tail] = $this->runs($a, $b);
        }
        $oldEnd = count($a) - $tail;
        $newEnd = count($b) - $tail;
        if (($oldEnd - $head) * ($newEnd - $head) > self::PAIR_BUDGET) {
            return null;
        }
        $result = [];
        for ($k = 0; $k < $head; $k++) {
            $result[] = [$k, $k];
        }
        [$i, $j] = [$head, $head];
        if ($oldEnd > $head && $newEnd > $head) {
            $directions = $this->packedDirections($a, $b, $head, $oldEnd, $newEnd, $tail > 0 ? $b[$newEnd] : null);
            [$i, $j] = $this->readPackedAnchors($directions, $head, $oldEnd, $newEnd, $result);
        }

        return $this->embedRest($a, $b, $i, $j, $result);
    }

    /**
     * C2-H-220: past the budget only the common runs are anchors; the items between them are not paired.
     *
     * @param list<int> $a
     * @param list<int> $b
     * @param int $head
     * @param int $tail
     *
     * @return list<array{int, int}>
     */
    public function runAnchors(array $a, array $b, int $head, int $tail): array
    {
        $result = [];
        for ($k = 0; $k < $head; $k++) {
            $result[] = [$k, $k];
        }
        $oldEnd = count($a) - $tail;
        $newEnd = count($b) - $tail;
        for ($k = 0; $k < $tail; $k++) {
            $result[] = [$oldEnd + $k, $newEnd + $k];
        }

        return $result;
    }

    /**
     * Two score rows and two direction bits per cell between the common runs: 2 takes the pair, 1 moves right in the
     * new list, 0 moves down in the old list. Scores leave out the trailing run, which adds the same length to every
     * cell; past the last column an old item can still pair with the first item of that run.
     *
     * @param list<int> $a
     * @param list<int> $b
     * @param int $head
     * @param int $oldEnd
     * @param int $newEnd
     * @param int|null $tailFirst The first item of the trailing run, if any.
     *
     * @return string One row of 32-bit little-endian words per old item, the last old item first.
     */
    private function packedDirections(array $a, array $b, int $head, int $oldEnd, int $newEnd, ?int $tailFirst): string
    {
        $width = $newEnd - $head;
        $row = array_fill(0, intdiv($width + self::WORD_CELLS - 1, self::WORD_CELLS), 0);
        $directions = '';
        $following = array_fill(0, $width + 1, 0);
        $current = $following;
        $lastShift = (($width - 1) & 15) << 1;
        for ($i = $oldEnd - 1; $i >= $head; $i--) {
            $item = $a[$i];
            $word = 0;
            $shift = $lastShift;
            $canMatch = $item === $tailFirst;
            $value = 0;
            for ($j = $width - 1; $j >= 0; $j--) {
                // `$value` still holds the cell to the right.
                if ($item === $b[$head + $j]) {
                    $value = $following[$j + 1] + 1;
                    $word |= 2 << $shift;
                    $canMatch = true;
                } elseif ($following[$j] > $value) {
                    $value = $following[$j];
                    $canMatch = false;
                } elseif ($canMatch) {
                    $word |= 1 << $shift;
                }
                $current[$j] = $value;
                if ($shift === 0) {
                    $row[$j >> 4] = $word;
                    $word = 0;
                    $shift = 30;
                } else {
                    $shift -= 2;
                }
            }
            $directions .= pack('V*', ...$row);
            [$following, $current] = [$current, $following];
        }

        return $directions;
    }

    /**
     * Follow the directions until the walk leaves the cells between the common runs.
     *
     * @param string $directions
     * @param int $head
     * @param int $oldEnd
     * @param int $newEnd
     * @param list<array{int, int}> $result Gets the anchors.
     *
     * @return array{int, int} The old and new index where the walk left.
     */
    private function readPackedAnchors(string $directions, int $head, int $oldEnd, int $newEnd, array &$result): array
    {
        // Little-endian words keep cell `j` of a row in byte `j >> 2`.
        $width = $newEnd - $head;
        $rows = $oldEnd - $head;
        $rowBytes = intdiv($width + self::WORD_CELLS - 1, self::WORD_CELLS) * 4;
        $i = 0;
        $j = 0;
        while ($i < $rows && $j < $width) {
            $byte = ord($directions[($rows - 1 - $i) * $rowBytes + ($j >> 2)]);
            $direction = ($byte >> (($j & 3) << 1)) & 3;
            if ($direction === 2) {
                $result[] = [$head + $i++, $head + $j++];
            } elseif ($direction === 1) {
                $j++;
            } else {
                $i++;
            }
        }

        return [$head + $i, $head + $j];
    }

    /**
     * Past the cells between the common runs, the shorter rest is a suffix of the longer one, so its earliest
     * embedding pairs every item of it.
     *
     * @param list<int> $a
     * @param list<int> $b
     * @param int $i
     * @param int $j
     * @param list<array{int, int}> $result
     *
     * @return list<array{int, int}>
     */
    private function embedRest(array $a, array $b, int $i, int $j, array $result): array
    {
        $m = count($a);
        $n = count($b);
        $oldShorter = $m - $i <= $n - $j;
        while ($i < $m && $j < $n) {
            if ($a[$i] === $b[$j]) {
                $result[] = [$i++, $j++];
            } elseif ($oldShorter) {
                $j++;
            } else {
                $i++;
            }
        }

        return $result;
    }
}
