<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Port of 0.1.18 tests/DeepCheckInlineRulingsTest.php::testTheFormatterKeepsACellDestination.
 */
final class CellDestinationPipeTest extends TestCase
{
    public function testLinkAndImageDestinationsKeepTheirCellPipes(): void
    {
        foreach ([1, 3, 5] as $slashes) {
            foreach (['', '!'] as $image) {
                $input = '| ' . $image . '[x](/a' . str_repeat('\\', $slashes) . "|b) |\n";
                $this->assertSame($input, Carve::format($input), $image . ':' . $slashes);
                $this->assertSame(Carve::render($input), Carve::render(Opts::doc(Carve::format($input))));
            }
        }
    }
}
