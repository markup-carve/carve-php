<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-M-023, C2-B-197: an image whose alt text wraps is no block image (carve#7516).
final class ImageAltWrapped7516Test extends TestCase
{
    /**
     * @var string
     */
    private const HINT = 'import-whitespace-normalized';

    /**
     * @return array<array{string}>
     */
    public static function formats(): array
    {
        return [['gfm'], ['markdown'], ['djot']];
    }

    #[DataProvider('formats')]
    public function testSourceFormatKeepsTheLineBreak(string $format): void
    {
        $result = HubImporter::import("![a\nb](/o)\n", ImportFormat::from($format));

        $this->assertSame("![a\nb](/o)\n", $result->source);
        $this->assertSame("<p><img src=\"/o\" alt=\"a\nb\"></p>", Carve::render($result->source));
    }

    /**
     * @return array<array{string, string, array<string>}>
     */
    public static function htmlProvider(): array
    {
        $hint = [self::HINT];

        return [
            ["<p>a</p><p><img src=\"/o\" alt=\"a\nb\"></p>", "a\n\n![a\nb](/o)\n", []],
            ["<img src=\"/o\" alt=\"a\nb\"><img src=\"/p\" alt=\"c\">", "![a\nb](/o)\n\n![c](/p)\n", []],
            ["<p class=\"c\"><img src=\"/o\" alt=\"a\nb\"></p>", "{.c}\n![a\nb](/o)\n", []],
            ["<ul><li><img src=\"/o\" alt=\"a\nb\"></li><li>x</li></ul>", "- ![a\n  b](/o)\n- x\n", []],
            ["<figure class=\"w\"><img src=\"/o\" alt=\"a\nb\" class=\"k\"></figure>", "{.w}\n![a\nb](/o){.k}\n", []],
            ["<p><img src=\"/o\" alt=\"a\n   b\"></p>", "![a\nb](/o)\n", $hint],
            ["<p><img src=\"/o\" alt=\"a \t\n\tb\"></p>", "![a\nb](/o)\n", $hint],
            ["<p><img src=\"/o\" alt=\"a\n\n \nb\"></p>", "![a\nb](/o)\n", $hint],
            ["<p><img src=\"/o\" alt=\"a&#13;\nb\"></p>", "![a\nb](/o)\n", $hint],
            [
                "<figure><img src=\"/o\" alt=\"a\n  b\"><figcaption>C</figcaption></figure>",
                "![a b](/o)\n^ C\n",
                [self::HINT, self::HINT],
            ],
            [
                "<table><tr><th>h</th></tr><tr><td><em><img src=\"/o\" alt=\"a\nb\"></em></td></tr></table>",
                "|= h |\n| /![a b](/o)/ |\n",
                $hint,
            ],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('htmlProvider')]
    public function testHtml(string $html, string $source, array $codes): void
    {
        $result = HtmlImporter::import($html);

        $this->assertSame($source, $result->source);
        $this->assertSame($codes, $result->codes());
    }

    // C2-W-097: the continued alt line escapes its marker, also when the document is large.
    public function testAListMarkerInAnItemIsEscaped(): void
    {
        $html = "<ul><li><img src=\"/o\" alt=\"a\n- b\"></li><li>x</li></ul>";

        $this->assertSame("- ![a\n  \\- b](/o)\n- x\n", HtmlImporter::import($html)->source);
        $this->assertSame([], HtmlImporter::import($html)->codes());
        $large = $html . str_repeat("<p>Some text.</p>\n", 4000);
        $this->assertSame([], HtmlImporter::import($large)->codes());
    }
}
