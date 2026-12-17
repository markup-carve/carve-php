<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DashTailTest extends TestCase
{
    public function testRegroupingDashesLeavesFollowingPunctuationAlone(): void
    {
        foreach (['x -------\-!', 'x -------\-a---\-!', '/x -------\-!/ q', '> - x -------\-?'] as $line) {
            $source = $line . "\n";
            self::assertSame($source, Carve::format($source));
            self::assertSame($source, Carve::write(Carve::parse($source)));
        }
    }

    public function testPairedSpansAroundRegroupedDashes(): void
    {
        foreach (['/', '*'] as $mark) {
            $span = $mark . 'x -----\-' . $mark;
            $adjacent = $mark . 'x ----\-------...' . $mark . " q\n";
            foreach ([$span . " q\n" => '{' . $span . "} q\n", $adjacent => $adjacent] as $source => $expected) {
                self::assertSame($expected, Carve::format($source));
                self::assertSame($expected, Carve::write(Carve::parse($source)));
            }
        }
    }

    public function testNeighborRepairDoesNotEscapeUnrelatedPunctuation(): void
    {
        foreach (['x!--\---', 'x.--\----!', 'x ---\----\-!', '/x --\--------\-/ q'] as $line) {
            $source = $line . "\n";
            self::assertSame($source, Carve::format($source));
            self::assertSame($source, Carve::write(Carve::parse($source)));
        }
        $source = "/x --------\\- --------\\-/ q\n";
        $expected = "{/x --------\\- --------\\-/} q\n";
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::write(Carve::parse($source)));
    }
}
