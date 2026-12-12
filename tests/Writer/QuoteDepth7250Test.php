<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class QuoteDepth7250Test extends TestCase
{
    public function testQuoteMarksPastDepthLimitRemainBareText(): void
    {
        foreach ([201, 202, 203, 204] as $marks) {
            $source = str_repeat('> ', $marks) . "x\n";
            self::assertSame($source, Carve::format($source), (string)$marks);
        }
    }

    public function testQuoteAtDepthLimitInsideTaskItemRemainsBareText(): void
    {
        $input = "- [ ] a\n  " . str_repeat('>', 199) . " x\n";
        $expected = "- [ ] a\n\n  " . str_repeat('> ', 199) . "x\n";
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
