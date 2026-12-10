<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve#7133: U+0000 in HTML text is U+FFFD (C2-M-003, C2-A-044). Port of carve-js import/test/html-nul-5837.test.ts.
 */
final class HtmlNulText7133Test extends TestCase
{
    public function testNulInTextIsReplaced(): void
    {
        $result = Carve::importDocument("<p>a\0b</p>");
        self::assertSame("a\u{FFFD}b\n", $result->source);
        self::assertSame("<p>a\u{FFFD}b</p>", Carve::render($result->source));
    }

    public function testNulInHeadingCodeAndAttributeAlike(): void
    {
        $result = Carve::importDocument("<h1>a\0b</h1><p title=\"x\0y\">c<code>d\0e</code></p>");
        self::assertSame("= a\u{FFFD}b\n\n{title=x\u{FFFD}y}\nc`d\u{FFFD}e`\n", $result->source);
    }

    public function testDjotReferenceToHeadingWithNulLandsOnIt(): void
    {
        $result = Carve::importDocument("# a\0b\n\n[a\0b][]\n", ...Opts::import(['from' => 'djot']));
        self::assertSame("= a\u{FFFD}b\n\n[a\u{FFFD}b](#a\u{FFFD}b)\n", $result->source);
        self::assertStringContainsString("<section id=\"a\u{FFFD}b\">", Carve::render($result->source));
    }
}
