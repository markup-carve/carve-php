<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * C2-H-220, C2-H-221: the anchors of a longest common subsequence of two lists of interned items, earliest old index
 * first, then earliest new index.
 *
 * @internal
 */
final readonly class LcsAnchors
{
    /**
     * Above this many score cells the table keeps two rows and two direction bits per cell.
     *
     * @var int
     */
    private const DENSE_CELLS = 500_000;

    /**
     * Two direction bits per cell, so one 32-bit word holds this many cells of a row, on any PHP integer width.
     *
     * @var int
     */
    private const WORD_CELLS = 16;

    /**
     * @param list<int> $a Item ids; equal items share an id.
     * @param list<int> $b
     *
     * @return list<array{int, int}>
     */
    public function of(array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        if ($m === 0 || $n === 0) {
            return [];
        }
        if ($m * $n > self::DENSE_CELLS) {
            return $this->readPackedAnchors($this->packedDirections($a, $b), $m, $n);
        }
        $width = $n + 1;
        $scores = array_fill(0, ($m + 1) * $width, 0);
        for ($i = $m - 1; $i >= 0; $i--) {
            $item = $a[$i];
            $row = $i * $width;
            $below = $row + $width;
            $value = 0;
            for ($j = $n - 1; $j >= 0; $j--) {
                if ($item === $b[$j]) {
                    $value = $scores[$below + $j + 1] + 1;
                } elseif ($scores[$below + $j] > $value) {
                    $value = $scores[$below + $j];
                }
                $scores[$row + $j] = $value;
            }
        }

        return $this->walkScores($scores, $a, $b);
    }

    /**
     * The anchors of the earliest old index, then the earliest new index, among alignments of the best length.
     *
     * @param array<int, int> $scores Row-major, `count($b) + 1` cells per row.
     * @param list<int> $a
     * @param list<int> $b
     *
     * @return list<array{int, int}>
     */
    private function walkScores(array $scores, array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        $width = $n + 1;
        $result = [];
        $i = 0;
        $j = 0;
        while ($scores[$i * $width + $j] > 0) {
            $remaining = $scores[$i * $width + $j];
            $found = null;
            for ($oi = $i; $oi < $m && $found === null && $scores[$oi * $width + $j] >= $remaining; $oi++) {
                $item = $a[$oi];
                $below = ($oi + 1) * $width + 1;
                for ($nj = $j; $nj < $n; $nj++) {
                    if ($item === $b[$nj] && $scores[$below + $nj] === $remaining - 1) {
                        $found = [$oi, $nj];

                        break;
                    }
                }
            }
            if ($found === null) {
                break;
            }
            $result[] = $found;
            [$i, $j] = [$found[0] + 1, $found[1] + 1];
        }

        return $result;
    }

    /**
     * Two score rows and two direction bits per alignment cell for long runs: 2 takes the pair, 1 moves right in the
     * new list, 0 moves down in the old list.
     *
     * @param list<int> $a
     * @param list<int> $b
     *
     * @return string One row of 32-bit little-endian words per old item, the last old item first.
     */
    private function packedDirections(array $a, array $b): string
    {
        $width = count($b);
        $row = array_fill(0, intdiv($width + self::WORD_CELLS - 1, self::WORD_CELLS), 0);
        $directions = '';
        $following = array_fill(0, $width + 1, 0);
        $current = $following;
        for ($i = count($a) - 1; $i >= 0; $i--) {
            $item = $a[$i];
            $word = 0;
            $shift = (($width - 1) & 15) << 1;
            $canMatch = false;
            $value = 0;
            for ($j = $width - 1; $j >= 0; $j--) {
                // `$value` still holds the cell to the right.
                if ($item === $b[$j]) {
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
     * @return list<array{int, int}>
     */
    private function readPackedAnchors(string $directions, int $oldLength, int $width): array
    {
        // Little-endian words keep cell `j` of a row in byte `j >> 2`.
        $rowBytes = intdiv($width + self::WORD_CELLS - 1, self::WORD_CELLS) * 4;
        $result = [];
        $i = 0;
        $j = 0;
        while ($i < $oldLength && $j < $width) {
            $byte = ord($directions[($oldLength - 1 - $i) * $rowBytes + ($j >> 2)]);
            $direction = ($byte >> (($j & 3) << 1)) & 3;
            if ($direction === 2) {
                $result[] = [$i++, $j++];
            } elseif ($direction === 1) {
                $j++;
            } else {
                $i++;
            }
        }

        return $result;
    }
}
