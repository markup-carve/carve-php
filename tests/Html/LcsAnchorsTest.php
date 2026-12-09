<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Html\LcsAnchors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-220, C2-H-221: both table layouts give the anchors of the earliest-index walk over the full score table.
 */
final class LcsAnchorsTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int, int}>
     */
    public static function shapes(): array
    {
        return [
            'empty old list' => [0, 5, 2, 1],
            'one item each' => [1, 1, 1, 2],
            'short, two symbols' => [9, 13, 1, 3],
            'short, many symbols' => [40, 33, 9, 4],
            'a row ending on a word boundary' => [64, 64, 2, 5],
            'a row one past a word boundary' => [65, 33, 2, 6],
            'past the dense limit, two symbols' => [760, 700, 1, 7],
            'past the dense limit, five symbols' => [700, 801, 4, 8],
        ];
    }

    #[DataProvider('shapes')]
    public function testAnchorsFollowTheEarliestIndexWalk(int $oldLength, int $newLength, int $symbols, int $seed): void
    {
        mt_srand($seed);
        $a = [];
        for ($i = 0; $i < $oldLength; $i++) {
            $a[] = mt_rand(0, $symbols);
        }
        $b = [];
        for ($i = 0; $i < $newLength; $i++) {
            $b[] = mt_rand(0, $symbols);
        }

        self::assertSame($this->reference($a, $b), (new LcsAnchors())->of($a, $b));
    }

    /**
     * @return array<string, array{list<int>, list<int>}>
     */
    public static function sharedRuns(): array
    {
        return [
            'old list is the trailing run' => [[0], [2, 1, 0, 1, 0]],
            'new list is the trailing run' => [[2, 1, 0, 1, 0], [0]],
            'trailing run repeats inside the middle' => [[3, 0, 1, 0, 1], [0, 1, 2, 0, 1]],
            'leading and trailing runs' => [[5, 0, 1, 2, 0, 1], [5, 1, 0, 3, 0, 1]],
            'identical lists' => [[0, 1, 0], [0, 1, 0]],
        ];
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     */
    #[DataProvider('sharedRuns')]
    public function testCommonRunsKeepTheEarliestIndexWalk(array $a, array $b): void
    {
        self::assertSame($this->reference($a, $b), (new LcsAnchors())->of($a, $b));
    }

    public function testRandomListsWithCommonRuns(): void
    {
        mt_srand(7953);
        $lcs = new LcsAnchors();
        for ($round = 0; $round < 2000; $round++) {
            $a = [];
            for ($i = mt_rand(0, 14); $i > 0; $i--) {
                $a[] = mt_rand(0, 3);
            }
            $b = $a;
            for ($edit = mt_rand(0, 3); $edit > 0; $edit--) {
                array_splice($b, mt_rand(0, count($b)), mt_rand(0, 1), [mt_rand(0, 3)]);
            }
            $b = array_values($b);
            self::assertSame($this->reference($a, $b), $lcs->of($a, $b));
        }
    }

    public function testPairBudget(): void
    {
        $lcs = new LcsAnchors();
        $a = [-1, ...range(0, 1999), -1];
        $atBudget = [-1, ...range(2000, 3999), -1];
        $pastBudget = [-1, ...range(2000, 4000), -1];

        self::assertSame([1, 1], $lcs->runs($a, $pastBudget));
        self::assertSame([[0, 0], [2001, 2001]], $lcs->of($a, $atBudget));
        self::assertNull($lcs->of($a, $pastBudget));
    }

    /**
     * The walk as C2-H-220 states it: from each cell, the first old index, then the first new index, whose pair
     * keeps the best length.
     *
     * @param list<int> $a
     * @param list<int> $b
     *
     * @return list<array{int, int}>
     */
    private function reference(array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        $scores = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));
        for ($i = $m - 1; $i >= 0; $i--) {
            for ($j = $n - 1; $j >= 0; $j--) {
                $scores[$i][$j] = $a[$i] === $b[$j]
                    ? $scores[$i + 1][$j + 1] + 1 : max($scores[$i + 1][$j], $scores[$i][$j + 1]);
            }
        }
        $result = [];
        $i = 0;
        $j = 0;
        while ($scores[$i][$j] > 0) {
            $found = null;
            for ($oi = $i; $oi < $m && $found === null; $oi++) {
                for ($nj = $j; $nj < $n; $nj++) {
                    if ($a[$oi] === $b[$nj] && $scores[$oi + 1][$nj + 1] === $scores[$i][$j] - 1) {
                        $found = [$oi, $nj];

                        break;
                    }
                }
            }
            self::assertNotNull($found);
            $result[] = $found;
            [$i, $j] = [$found[0] + 1, $found[1] + 1];
        }

        return $result;
    }
}
