<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class Port01GfmBatch5Test extends TestCase
{
    public function testOptInHighlight(): void
    {
        // 0.1.18: MarkdownToCarve convertHighlight; carve#7029.
        self::assertSame("a ==hot== word\n", Carve::importDocument('a ==hot== word', ...Opts::import(['from' => 'gfm']))->source);
        $result = Carve::importDocument('a ==hot== word', ...Opts::import(['from' => 'gfm', 'highlight' => true]));
        self::assertSame("a {=hot=} word\n", $result->source);
        self::assertSame('<p>a <mark>hot</mark> word</p>', Carve::render($result->source));
    }

    public function testHighlightIsGfmOnly(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::importDocument('==hot==', ...Opts::import(['from' => 'djot', 'highlight' => true]));
    }

    public function testHighlightPairsStayInsideOnePlainTextRun(): void
    {
        // 0.1.17 JS: markdown-migrate.test.ts reads pairs per text token; carve-js import/src/hub.ts dialectHtml.
        $cases = [
            'a ==a b==y' => "a =a b=y\n",
            '===x== a' => "={=x=} a\n",
            '==a\\*b== x' => "==a*b== x\n",
            '==a&amp;b== x' => "==a&b== x\n",
            '\\==x== a' => "==x== a\n",
            '`==c==` ==d==' => "`==c==` {=d=}\n",
            '[==x==](/u)' => "[{=x=}](/u)\n",
            '![==x==](i)' => "![x](i)\n",
            '==*x*== e' => "==/x/== e\n",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame(
                $expected,
                Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'highlight' => true]))->source,
                $input,
            );
        }
        self::assertSame(
            "a {=hot=} word\n",
            Carve::importDocument('a ==hot== word', ...Opts::import(['from' => 'markdown', 'highlight' => true]))->source,
        );
    }

    public function testEscapedPunctuationEmailKeepsLink(): void
    {
        // 0.1.17 JS: markdown-autolink-escapes.test.ts; carve#7113.
        $result = Carve::importDocument('<foo\\+@bar.example.com>', ...Opts::import(['from' => 'gfm']));
        self::assertSame("<[foo+\\@bar.example.com](mailto:foo+@bar.example.com)>\n", $result->source);
        self::assertSame(
            '<p>&lt;<a href="mailto:foo+@bar.example.com">foo+@bar.example.com</a>&gt;</p>',
            Carve::render($result->source),
        );
    }

    public function testEscapedPlusEmailLiteralReadsAsMicromarkReadsIt(): void
    {
        // 0.1.17 JS: markdown-autolink-escapes.test.ts; carve-js import/src/gfm-email-escapes.ts.
        $cases = [
            'x\\+y\\+z@bar.example.com' => "[x+y+z@bar.example.com](mailto:x+y+z@bar.example.com)\n",
            'a_a\\+@a_b.cd' => "[a_a+\\@a_b.cd](mailto:a_a+@a_b.cd)\n",
            '[x a\\+@b.cd](/u)' => "[x a+\\@b.cd](/u)\n",
            '/a\\+b@c.de' => "/[a+b@c.de](mailto:a+b@c.de)\n",
            '<a\\#@b.cd>' => "<a#\\@b.cd>\n",
            'a\\.b\\+c@x.com' => "[a.b+c@x.com](mailto:a.b+c@x.com)\n",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source, $input);
        }
    }

    public function testQuoteMarksPastTheCapAreSpaced(): void
    {
        // 0.1.17 JS: markdown-import-quote-depth.test.ts; carve-js import/src/gfm-quote-cap.ts.
        $source = Carve::importDocument(
            str_repeat('>', 203) . " x\n" . str_repeat('>', 203) . ' y',
            ...Opts::import(['from' => 'gfm']),
        )->source;
        self::assertStringContainsString('<p>&gt; &gt; &gt; x' . "\n" . '&gt; &gt; &gt; y</p>', Carve::render($source));
    }

    public function testQuoteBeyondCarveDepthIsText(): void
    {
        // 0.1.17 JS: markdown-import-quote-depth.test.ts; carve#7114.
        $result = Carve::importDocument(str_repeat('>', 201) . ' x', ...Opts::import(['from' => 'gfm']));
        self::assertSame(str_repeat('> ', 200) . "> x\n", $result->source);
    }

    public function testDestinationsKeepAuthoredGlyphsAndPercentEscapes(): void
    {
        // 0.1.18: MarkdownEditorialLinkDestinationTest and MarkdownUrlEncodingTest; carve#7043. References keep their
        // authored form and definitions (carve#7070, ruling on carve#7059).
        $cases = [
            '[x](<é/中?q=a&b=c>)' => "[x](é/中?q=a&b=c)\n",
            '[x](a%zz)' => "[x](a%zz)\n",
            '[a](/ü.png) and ![b](/ü.png) and [c](/%C3%BC)' => "[a](/ü.png) and ![b](/ü.png) and [c](/%C3%BC)\n",
            '[x](http://u/[a])' => "[x](http://u/[a])\n",
            '[x](/a[b]c%25\\)d)' => "[x](/a[b]c%25\\)d)\n",
            "[x][u] [y][u]\n\n[u]: /ü.png" => "[x][u] [y][u]\n\n[u]: /ü.png\n",
            '/ü.png [x](/%C3%BC)' => "/ü.png [x](/%C3%BC)\n",
            "[a][u] [b](/中)\n\n[u]: /ü.png" => "[a][u] [b](/中)\n\n[u]: /ü.png\n",
            "[a][u] [b][v]\n\n[u]: /ü\n[v]: /%C3%BC" => "[a][u] [b][v]\n\n[u]: /ü\n\n[v]: /%C3%BC\n",
            '`[y](/ü)` [x](/%C3%BC)' => "`[y](/ü)` [x](/%C3%BC)\n",
            "```\n[y](/ü)\n```\n\n[x](/%C3%BC)" => "```\n[y](/ü)\n```\n\n[x](/%C3%BC)\n",
            '[![alt](/ü)](/%C3%BC)' => "[![alt](/ü)](/%C3%BC)\n",
            "[x][u]\n\n[u]:\n  /ü" => "[x][u]\n\n[u]: /ü\n",
            '\\[fake](/ü) [real](/%C3%BC)' => "\\[fake](/ü) [real](/%C3%BC)\n",
            "`\n[fake](/ü)\n` [real](/%C3%BC)" => "`[fake](/ü)` [real](/%C3%BC)\n",
            "[x][u]\n\n\\[u]: /ü\n\n[u]: /%C3%BC" => "[x][u]\n\n\\[u]: /ü\n\n[u]: /%C3%BC\n",
            "[x][a\\]b]\n\n[a\\]b]: /ü" => "[x][a\\]b]\n\n[a\\]b]: /ü\n",
            '[x](</a b>)' => "[x](/a%20b)\n",
            "[x](\n/ü)" => "[x](/ü)\n",
            '`unmatched ``[fake](/ü)`` [real](/%C3%BC)' => "\\`unmatched `[fake](/ü)` [real](/%C3%BC)\n",
            '![fake [x](/ü)](/a) [real](/%C3%BC)' => "![fake x](/a) [real](/%C3%BC)\n",
            "[x](<a\tb>)" => "[x](a%09b)\n",
            "[x][a\nb]\n\n[a\nb]: /ü" => "[x][a b]\n\n[a b]: /ü\n",
            "[x][u]\r\n\r\n[u]:\r\n  /ü" => "[x][u]\n\n[u]: /ü\n",
            "[x][a>b]\n\n[a>b]: /ü" => "[x][a>b]\n\n[a>b]: /ü\n",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        }
        $nonLinks = [
            "    [fake](/ü)\n\n[real](/%C3%BC)",
            "\t[fake](/ü)\n\n[real](/%C3%BC)",
            "<!-- [fake](/ü) -->\n\n[real](/%C3%BC)",
            "<div>\n[fake](/ü)\n</div>\n\n[real](/%C3%BC)",
        ];
        foreach ($nonLinks as $input) {
            self::assertStringContainsString(
                "[real](/%C3%BC)\n",
                Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source,
            );
        }
        // carve#7070: the reference keeps its form, and the definition its own destination, not the paragraph line's.
        self::assertStringEndsWith(
            "[real][u]\n\n[u]: /%C3%BC\n",
            Carve::importDocument("text\n[u]: /ü\n\n[real][u]\n\n[u]: /%C3%BC", ...Opts::import(['from' => 'gfm']))->source,
        );
    }
}
