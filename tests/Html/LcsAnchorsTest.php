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
