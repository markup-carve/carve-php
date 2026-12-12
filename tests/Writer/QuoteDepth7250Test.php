<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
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
}
