<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: rounds of a kind rescue that ask at every second inline do not foresee the next one from that distance.
 */
final class GuessedCloserTest extends TestCase
{
    public function testACloserNoRoundAsksForStaysBare(): void
    {
        $html = '<p>' . str_repeat('<b>y *}</b> ', 6) . '<sub>y *}</sub> <b>y *}</b></p>';

        self::assertSame(
            str_repeat('{*y \*}*} ', 6) . "{,y *},} {*y \\*}*}\n",
            Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source,
        );
    }
}
