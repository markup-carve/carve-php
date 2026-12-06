<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-133: a pass of the repair records its parses for a pass that stands in for it, but not the tree of each one, so
 * the memory of a long chain of rounds does not grow with the rounds (carve-php#6340).
 */
final class RepairPassMemoryTest extends TestCase
{
    public function testChainOfRoundsKeepsNoTreePerRound(): void
    {
        $input = str_repeat('[', 400) . str_repeat("[a *[a][]*[x]: /u\n", 200);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'markdown']));
        $peak = memory_get_peak_usage() - $before;

        self::assertSame([], $result->diagnostics);
        self::assertSame('\[a /\[a][]/[x]: \/u', explode("\n", $result->source)[100]);
        // One tree per round held about 370 MB here.
        self::assertLessThan(96 * 1024 * 1024, $peak);
    }
}
