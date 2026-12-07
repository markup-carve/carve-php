<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Ast\Node;

/**
 * C2-H-220, C2-H-221: align two sibling lists by a longest common subsequence with the earliest-index tie rule, then
 * pair the rest of each gap by the earliest compatible item.
 *
 * @internal
 * @template T of \MarkupCarve\Carve\Ast\Node|string
 */
final readonly class DiffAlignment
{
    /**
     * Above this many score cells the table keeps two rows and two direction bits per cell.
     *
     * @var int
     */
    private const DENSE_CELLS = 500_000;

    /**
     * @param \Closure(T, T): bool $equal
     * @param (\Closure(T, T): bool)|null $compatible Null when gap items never pair, as for text tokens.
     */
    public function __construct(private Closure $equal, private ?Closure $compatible = null)
    {
    }

    /**
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep>
     */
    public function align(array $a, array $b): array
    {
        $oldCount = count($a);
        $newCount = count($b);
        $head = 0;
        while ($head < $oldCount && $head < $newCount && ($this->equal)($a[$head], $b[$head])) {
            $head++;
        }
        $tail = 0;
        while (
            $tail < $oldCount - $head && $tail < $newCount - $head
            && ($this->equal)($a[$oldCount - $tail - 1], $b[$newCount - $tail - 1])
        ) {
            $tail++;
        }
        $out = [];
        for ($i = 0; $i < $head; $i++) {
            $out[] = new DiffStep(DiffStepKind::Same, $a[$i], $b[$i]);
        }
        $left = array_slice($a, $head, $oldCount - $head - $tail);
        $right = array_slice($b, $head, $newCount - $head - $tail);
        $oi = 0;
        $ni = 0;
        foreach ($this->anchors($left, $right) as [$o, $n]) {
            array_push($out, ...$this->gap(array_slice($left, $oi, $o - $oi), array_slice($right, $ni, $n - $ni)));
            $out[] = new DiffStep(DiffStepKind::Same, $left[$o], $right[$n]);
            $oi = $o + 1;
            $ni = $n + 1;
        }
        array_push($out, ...$this->gap(array_slice($left, $oi), array_slice($right, $ni)));
        for ($i = $tail; $i > 0; $i--) {
            $out[] = new DiffStep(DiffStepKind::Same, $a[$oldCount - $i], $b[$newCount - $i]);
        }

        return $out;
    }

    /**
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return list<array{int, int}>
     */
    private function anchors(array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        if ($m * $n > self::DENSE_CELLS) {
            return $this->packedAnchors($a, $b);
        }
        $scores = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));
        for ($i = $m - 1; $i >= 0; $i--) {
            for ($j = $n - 1; $j >= 0; $j--) {
                $scores[$i][$j] = ($this->equal)($a[$i], $b[$j])
                    ? 1 + $scores[$i + 1][$j + 1] : max($scores[$i + 1][$j], $scores[$i][$j + 1]);
            }
        }

        return $this->walkScores($scores, $a, $b);
    }

    /**
     * The anchors of the earliest old index, then the earliest new index, among alignments of the best length.
     *
     * @param array<int, array<int, int>> $scores
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return list<array{int, int}>
     */
    private function walkScores(array $scores, array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        $result = [];
        $i = 0;
        $j = 0;
        while ($scores[$i][$j] > 0) {
            $remaining = $scores[$i][$j];
            $found = null;
            for ($oi = $i; $oi < $m && $found === null && $scores[$oi][$j] >= $remaining; $oi++) {
                for ($nj = $j; $nj < $n; $nj++) {
                    if (($this->equal)($a[$oi], $b[$nj]) && $scores[$oi + 1][$nj + 1] === $remaining - 1) {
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
     * Two score rows and two direction bits per alignment cell for long runs.
     *
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return list<array{int, int}>
     */
    private function packedAnchors(array $a, array $b): array
    {
        $width = count($b);
        $directions = str_repeat("\0", intdiv(count($a) * $width + 3, 4));
        $following = array_fill(0, $width + 1, 0);
        $current = array_fill(0, $width + 1, 0);
        for ($i = count($a) - 1; $i >= 0; $i--) {
            $canMatchRight = false;
            for ($j = $width - 1; $j >= 0; $j--) {
                $diagonal = ($this->equal)($a[$i], $b[$j]);
                $value = $diagonal ? $following[$j + 1] + 1 : max($following[$j], $current[$j + 1]);
                $current[$j] = $value;
                $canMatch = $diagonal || ($value === $current[$j + 1] && $canMatchRight);
                $at = $i * $width + $j;
                $byte = intdiv($at, 4);
                $direction = $diagonal ? 2 : ($canMatch ? 1 : 0);
                $directions[$byte] = chr((ord($directions[$byte]) | ($direction << (($at & 3) * 2))) & 255);
                $canMatchRight = $canMatch;
            }
            [$following, $current] = [$current, $following];
        }

        return $this->readPackedAnchors($directions, count($a), $width);
    }

    /**
     * @return list<array{int, int}>
     */
    private function readPackedAnchors(string $directions, int $oldLength, int $width): array
    {
        $result = [];
        $i = 0;
        $j = 0;
        while ($i < $oldLength && $j < $width) {
            $at = $i * $width + $j;
            $direction = (ord($directions[intdiv($at, 4)]) >> (($at & 3) * 2)) & 3;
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

    /**
     * Pair each old item of a gap with the earliest unpaired compatible new item after the last pair.
     *
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep>
     */
    private function gap(array $a, array $b): array
    {
        $out = [];
        $search = 0;
        $n = count($b);
        foreach ($a as $old) {
            $match = $this->compatibleAt($old, $b, $search);
            if ($match === null) {
                $out[] = new DiffStep(DiffStepKind::Old, $old);

                continue;
            }
            for ($j = $search; $j < $match; $j++) {
                $out[] = new DiffStep(DiffStepKind::New, null, $b[$j]);
            }
            $out[] = new DiffStep(DiffStepKind::Pair, $old, $b[$match]);
            $search = $match + 1;
        }
        for ($j = $search; $j < $n; $j++) {
            $out[] = new DiffStep(DiffStepKind::New, null, $b[$j]);
        }

        return $out;
    }

    /**
     * @param T $old
     * @param list<T> $b
     * @param int $from
     */
    private function compatibleAt(Node|string $old, array $b, int $from): ?int
    {
        if ($this->compatible === null) {
            return null;
        }
        for ($j = $from, $n = count($b); $j < $n; $j++) {
            if (($this->compatible)($old, $b[$j])) {
                return $j;
            }
        }

        return null;
    }
}
