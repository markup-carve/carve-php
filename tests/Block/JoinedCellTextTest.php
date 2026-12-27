<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-184: the fragments of a continued cell join to one text.
 */
final class JoinedCellTextTest extends TestCase
{
    public function testFragmentsJoinAroundOtherNodes(): void
    {
        $texts = [];
        foreach ((new NodeWalker(Carve::parse("| a |\n+ b |\n+ *c* d |\n+ e\\ |\n+ f |\n+ g |\n")))->all() as $node) {
            if ($node instanceof Text) {
                $texts[] = [$node->value, $node->pos === null];
            }
        }

        self::assertSame([['a b ', true], ['c', false], [' d e', true], ['f g', true]], $texts);
    }

    public function testLongContinuedCellIsLinear(): void
    {
        self::seconds(100);
        $small = self::seconds(4000);

        // The quadratic join took over 60 times as long for 8 times the lines.
        self::assertLessThan(25 * $small, self::seconds(32000));
    }

    private static function seconds(int $lines): float
    {
        $source = "| start |\n" . str_repeat('+ ' . str_repeat('word ', 14) . "|\n", $lines);
        $start = getrusage();
        Carve::parse($source);
        $end = getrusage();
        self::assertIsArray($start);
        self::assertIsArray($end);

        return $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'] + ($end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6;
    }
}
