<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-js#6360 (C2-W-088, CC-3312): the bulk backtick candidate still forms a code span from the second tick of the
 * first run and loses the link, so the candidate from the bare text with only the openers of the bare and the failed
 * verify parse is the form. The shapes are those of carve-js `writer-gate-6360.test.ts`.
 */
final class ReportedOpenersFallbackTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideParagraphs(): array
    {
        return [
            'ticket' => ['z ```a[\\`\\`a]()a`` *b*', "z `\\``a[\\``a]()a`` *b*\n"],
            'no sibling' => ['z ```a[\\`\\`a]()a``', "z `\\``a[\\``a]()a``\n"],
            'emphasis before' => ['x *y* ```a[\\`\\`a](u)a`` b', "x *y* `\\``a[\\``a](u)a`` b\n"],
            'line start' => ['```a[\\`\\`a]()a`` *b*', "`\\``a[\\``a]()a`` *b*\n"],
            'list item' => ['- ```a[\\`\\`a]()a`` *b*', "- `\\``a[\\``a]()a`` *b*\n"],
            'quote' => ['> ```a[\\`\\`a]()a`` *b*', "> `\\``a[\\``a]()a`` *b*\n"],
            'second line' => ["a\n```a[\\`\\`a]()a``", "a\n`\\``a[\\``a]()a``\n"],
            'four ticks' => ['````a[\\`\\`\\`a]()a``` *b*', "`\\```a[\\```a]()a``` *b*\n"],
        ];
    }

    #[DataProvider('provideParagraphs')]
    public function testFormatTakesTheReportedOpenersOnly(string $source, string $expected): void
    {
        $formatted = Carve::format($source);

        $this->assertSame($expected, $formatted);
        $this->assertSame(Carve::toHtml($source), Carve::toHtml($formatted));
    }
}
