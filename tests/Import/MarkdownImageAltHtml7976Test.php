<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CommonMark 6.4: the alternative text of an image is the plain string of its description, which raw HTML is not part of.
 */
final class MarkdownImageAltHtml7976Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function descriptions(): array
    {
        return [
            'tag pair' => ["![<b>hi</b>](url)\n", "![hi](url)\n"],
            'nested in emphasis and a link' => ["![*<i>x</i>* [<u>y</u>](l)](url)\n", "![x y](url)\n"],
            'comment' => ["![a<!-- c --> b](url)\n", "![a b](url)\n"],
            'reference image' => ["![<b>hi</b>][r]\n\n[r]: /u\n", "![hi][r]\n\n[r]: /u\n"],
            'only a tag' => ["![<b>](url)\n", "![](url)\n"],
            'text that looks like a tag' => ["![\\<b> `<i>` &lt;u&gt;](url)\n", "![<b> <i> <u>](url)\n"],
        ];
    }

    #[DataProvider('descriptions')]
    public function testAnImageDescriptionKeepsNoTags(string $markdown, string $expected): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => $from]))->source, $from);
        }
    }

    public function testRawHtmlOutsideAnImageStaysRaw(): void
    {
        $result = Carve::importDocument("a <b>b</b> ![<b>c</b>](u)\n", ...Opts::import(['from' => 'markdown']));

        $this->assertSame("a `<b>`{=html}b`</b>`{=html} ![c](u)\n", $result->source);
    }
}
