<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7363 (C2-M-051, C2-M-015 to C2-M-018): the alt text a denied image falls back to is inline text, so its line
 * feeds are soft breaks. Port of carve-js#6095.
 */
final class DeniedImageAltLines7363Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<string>}>
     */
    public static function shapes(): array
    {
        return [
            'sole line feed in an item (CC-2798)' => [
                "<ul><li><img src=\"javascript:x\" alt=\"\n\"></li></ul>",
                "- %%\n",
                ['import-destination-denied', 'import-whitespace-normalized'],
            ],
            'interior line feed (CC-2799)' => [
                "<ul><li><img src=\"javascript:x\" alt=\"a\nb\"></li></ul>",
                "- a\n  b\n",
                ['import-destination-denied'],
            ],
            'edge line feed in a span with a title' => [
                "<ul><li><img src=\"javascript:x\" alt=\"\na\" title=\"tip\"></li></ul>",
                "- [a]{title=tip}\n",
                ['import-destination-denied', 'import-whitespace-normalized'],
            ],
            'spaces around a line feed in a span with a class' => [
                "<p><img src=\"javascript:x\" alt=\"a \n b\" class=\"c\"></p>",
                "[a\nb]{.c}\n",
                ['import-destination-denied', 'import-whitespace-normalized'],
            ],
            'caption' => [
                "<table><caption><img src=\"javascript:x\" alt=\"a\nb\"></caption><tr><td>c</td></tr></table>",
                "| c |\n^ a\n  b\n",
                ['import-destination-denied'],
            ],
            'figure body' => [
                "<figure><img src=\"javascript:x\" alt=\"a\nb\"><figcaption>cap</figcaption></figure>",
                "::: figure\na\nb\n:::\n^ cap\n",
                ['import-destination-denied'],
            ],
            'edge whitespace inside an authored span stays (carve#7454)' => [
                '<p><span class="c"> a </span></p>',
                "[ a ]{.c}\n",
                [],
            ],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('shapes')]
    public function testDeniedImageAltLines(string $html, string $source, array $codes): void
    {
        $result = Carve::importDocument($html);

        $this->assertSame($source, $result->source);
        $this->assertSame($codes, $result->codes());
    }

    public function testDjotSpanKeepsItsEdgeWhitespaceAsIn01(): void
    {
        $this->assertSame("[ a ]{.c} b\n", Carve::importDocument("[ a ]{.c} b\n", ...Opts::import(['from' => 'djot']))->source);
    }

    public function testFallbackReadsAsTheSameTextAcrossVariants(): void
    {
        $wraps = [
            ['<p>', '</p>'], ['<ul><li>', '</li></ul>'], ['<ol><li>', '</li></ol>'],
            ['<blockquote><p>', '</p></blockquote>'], ['<ul><li><p>', '</p></li></ul>'],
        ];
        $alts = ["\n", "a\nb", "\na", "a\n", "a\n\nb", " a\nb ", "a\r\nb", "a\tb\nc"];
        for ($index = 0; $index < 1000; $index++) {
            [$open, $close] = $wraps[$index % count($wraps)];
            $alt = $alts[intdiv($index, count($wraps)) % count($alts)];
            $lead = intdiv($index, 40) % 2 ? 'x ' : '';
            $tail = intdiv($index, 80) % 2 ? ' y' : '';
            $nested = intdiv($index, 160) % 2 ? '<em>' : '';
            $endNested = $nested !== '' ? '</em>' : '';
            $shift = str_repeat('z', intdiv($index, 320) % 4);
            $content = "$shift$lead$nested<img src=\"javascript:x\" alt=\"$alt\">$endNested$tail";
            $text = "$shift$lead$nested" . htmlspecialchars($alt, ENT_NOQUOTES) . "$endNested$tail";
            $image = Carve::importDocument("$open$content$close");
            $plain = Carve::importDocument("$open$text$close");
            $this->assertSame($plain->source, $image->source, "$index: $content");
            $this->assertNotContains('field-unspellable', $image->codes(), "$index: $content");
            $this->assertNotContains('structure-unspellable', $image->codes(), "$index: $content");
        }
    }
}
