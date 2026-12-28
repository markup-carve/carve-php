<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-133: a long escape chain keeps no tree per step, so its memory does not grow with the chain (carve-php#6340).
 * The old round procedure held one tree per round; the budget stays for the Stage B procedure (carve#6579).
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
        self::assertSame('\[a /\[a\]\[\]/\[x\]\: \/u', explode("\n", $result->source)[100]);
        // One tree per round held about 370 MB here.
        self::assertLessThan(96 * 1024 * 1024, $peak);
    }
}
