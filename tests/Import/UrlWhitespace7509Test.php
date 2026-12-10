<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-M-050: whitespace in an HTML destination or title is spelled, not refused (carve#7509).
final class UrlWhitespace7509Test extends TestCase
{
    /**
     * @var string
     */
    private const HINT = 'import-whitespace-normalized';

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    private function assertImport(string $html, string $source, array $codes = []): void
    {
        $result = HtmlImporter::import($html);

        $this->assertSame($source, $result->source, $html);
        $this->assertSame($codes, $result->codes(), $html);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function destinationProvider(): array
    {
        return [
            ['my pic.png', 'my%20pic.png'], ['a  b', 'a%20%20b'], ["a\tb", 'a%09b'], ["a\nb", 'a%0Ab'], ['a&#13;b', 'a%0Db'],
            [' /u ', '/u'], ["\n  /u\n", '/u'], ['  ', ''], ["a\u{A0}b", "a\u{A0}b"], ["\u{A0}a", "\u{A0}a"],
        ];
    }

    #[DataProvider('destinationProvider')]
    public function testDestination(string $value, string $url): void
    {
        $this->assertImport("<p>x <a href=\"$value\">t</a></p>", "x [t]($url)\n");
        $this->assertImport("<p>x <img src=\"$value\" alt=\"t\"></p>", "x ![t]($url)\n");
        $this->assertImport("<figure><img src=\"$value\" alt=\"t\"><figcaption>c</figcaption></figure>", "![t]($url)\n^ c\n");
    }

    public function testStillDeniesASchemeThatWhitespaceHides(): void
    {
        $this->assertImport("<p>x <a href=\" java\nscript:x\">t</a></p>", "x t\n", ['import-destination-denied']);
    }

    public function testIgnoresAnAutolinkCarrierWithWhitespace(): void
    {
        $html = '<p><a href="/o b" data-carve-autolink>/o b</a></p>';
        $this->assertImport($html, "[/o b](/o%20b)\n", ['import-carrier-ignored']);
    }

    public function testKeepsAReferenceToAHeadingWhoseIdHoldsASpace(): void
    {
        $source = "{id=\"a b\"}\n= Kay\n\n[t][Kay] [Kay][]\n";
        $this->assertImport(Carve::render($source, ...Opts::render(['roundtrip' => true])), $source);
        $html = '<h1 id="a b">Kay</h1><p><a href="#a c" data-carve-ref="Kay">t</a></p>';
        $this->assertImport($html, "{id=\"a b\"}\n= Kay\n\n[t][Kay]\n\n[Kay]: #a%20c\n");
        $this->assertImport('<p><a href="#a c" data-carve-ref="a[b">t</a></p>', "[t](#a%20c)\n", ['import-carrier-ignored']);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function titleProvider(): array
    {
        return [["a\nb", 'a b'], ["a\r\nb", 'a b'], ['a&#13;b', 'a b'], ["a\n\n b", 'a   b'], ["a\tb", "a\tb"]];
    }

    #[DataProvider('titleProvider')]
    public function testTitle(string $value, string $title): void
    {
        $codes = $value === "a\tb" ? [] : [self::HINT];
        $this->assertImport("<p>x <a href=\"/o\" title=\"$value\">t</a></p>", "x [t](/o \"$title\")\n", $codes);
        $this->assertImport("<p>x <img src=\"/o\" alt=\"t\" title=\"$value\"></p>", "x ![t](/o \"$title\")\n", $codes);
        $html = "<p>x <a href=\"/o\" title=\"$value\" data-carve-ref=\"k\">t</a></p>";
        $this->assertImport($html, "x [t][k]\n\n[k]: /o \"$title\"\n", $codes);
    }

    public function testReportsATitleOnceWhereTheElementIsReadTwice(): void
    {
        $html = "<p><a href=\"/o\" title=\"a\nb\" data-carve-ref=\"a[b\">t</a></p>";
        $this->assertImport($html, "[t](/o \"a b\")\n", [self::HINT, 'import-carrier-ignored']);
        $html = "<p><span class=\"comment-start\" data-comment-id=\"c\">n</span><a href=\"/o\" title=\"a\nb\">t</a>"
            . '<span class="comment-end" data-comment-id="c"></span></p>';
        $this->assertContains(self::HINT, HtmlImporter::import($html)->codes());
    }

    public function testAMarkdownTitleReportsItsLineBreak(): void
    {
        $codes = HubImporter::import("[t](/o \"a\nb\")\n", ImportFormat::Markdown)->codes();
        $this->assertContains(self::HINT, $codes);
    }

    public function testReadsBackAsTheImportedTree(): void
    {
        $parts = ['a', ' ', "\t", "\n", '&#13;', "\u{A0}", '(', '#', '%20', '&quot;'];
        foreach ($parts as $first) {
            foreach ($parts as $second) {
                $value = $first . $second . 'a';
                foreach (["<a href=\"$value\">t</a>", "<img src=\"$value\" alt=\"t\">", "<a href=\"/o\" title=\"$value\">t</a>"] as $html) {
                    $result = HtmlImporter::import("<p>x $html</p>");
                    $this->assertSame([], array_diff($result->codes(), [self::HINT]), $html);
                    $this->assertNotNull($result->tree);
                    $this->assertSame(Carve::render($result->tree), Carve::render($result->source), $html);
                }
            }
        }
    }
}
