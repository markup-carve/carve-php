<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class Port01DjotQuotesTest extends TestCase
{
    public function testDjotClosingQuoteAfterSlash(): void
    {
        // 0.1.18: Converter/DjotClosingQuoteAfterSlashTest::testDjotQuoteDirectionIsKept.
        $result = Carve::importDocument('In "a/" end.', ['from' => 'djot']);
        $this->assertSame("In “a/” end.\n", $result->source);
        $this->assertSame('<p>In “a/” end.</p>', Carve::render($result->source));
    }

    public function testDjotInWordDoubleQuote(): void
    {
        // 0.1.18: Converter/DjotInWordDoubleQuoteTest.
        foreach (['a"c"', '[a](url)"c"', 'a{#x}"c"'] as $source) {
            $result = Carve::importDocument($source, ['from' => 'djot']);
            $this->assertStringEndsWith("“c”\n", $result->source);
        }
    }
}
