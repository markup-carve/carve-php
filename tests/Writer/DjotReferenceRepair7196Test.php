<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\RoundTrace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-133: alternating reference escapes advance in a bounded number of repair rounds (carve#7196).
 */
final class DjotReferenceRepair7196Test extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function lineCounts(): iterable
    {
        yield '400 lines' => [400];
        yield '800 lines' => [800];
    }

    #[DataProvider('lineCounts')]
    public function testReferenceLinesTakeBoundedRepairRounds(int $lines): void
    {
        $rounds = 0;
        RoundTrace::$hook = static function () use (&$rounds): void {
            $rounds++;
        };
        try {
            $result = Carve::importDocument(str_repeat("[a [a][][x]: /u\n", $lines), ...Opts::import(['from' => 'djot']));
        } finally {
            RoundTrace::$hook = null;
        }

        self::assertLessThan(80, $rounds);
        self::assertCount($lines + 1, explode("\n", $result->source));
        self::assertSame(array_fill(0, 100, 'structure-unspellable'), $result->codes());
    }
}
