<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-M-052: a line break in an attribute value or a title is read as a space (carve#7519).
final class ValueLineBreak7519Test extends TestCase
{
    /**
     * @var string
     */
    private const HINT = 'import-whitespace-normalized';

    /**
     * @param string $input
     * @param string $source
     * @param array<string> $codes
     * @param string $from
     */
    private function assertImport(string $input, string $source, array $codes = [self::HINT], string $from = 'html'): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));

        $this->assertSame($source, $result->source, $input);
        $this->assertSame($codes, $result->codes(), $input);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function valueProvider(): array
    {
        return [
            ['<p>x <span title="a@b">t</span></p>', "x [t]{title=\"a b\"}\n"],
            ['<p title="a@b">x</p>', "{title=\"a b\"}\nx\n"],
            ['<p id="a@b">x</p>', "{id=\"a b\"}\nx\n"],
            ['<h2 id="a@b">x</h2>', "{id=\"a b\"}\n== x\n"],
            ['<p>x <b title="a@b">t</b></p>', "x *t*{title=\"a b\"}\n"],
            ['<p>x <a title="a@b">t</a></p>', "x [t]{title=\"a b\"}\n"],
            ['<p>x <a href="/o" rel="a@b">t</a></p>', "x [t](/o){rel=\"a b\"}\n"],
            ['<p>x <img src="/o" alt="t" data-q="a@b"></p>', "x ![t](/o){data-q=\"a b\"}\n"],
            ['<p><abbr title="a@b">HT</abbr> x</p>', "[HT]{abbr=\"a b\"} x\n"],
            ['<p><time datetime="a@b">x</time></p>', "[x]{time=\"a b\"}\n"],
            ['<pre title="a@b"><code>x</code></pre>', "``` \"a b\"\nx\n```\n"],
            ['<ul><li title="a@b">x</li></ul>', "-{title=\"a b\"} x\n"],
            ['<table><tr><td title="a@b">x</td></tr></table>', "|{title=\"a b\"} x |\n"],
            ['<p style="color:red;@top:1px">x</p>', "{style=\"color:red; top:1px\"}\nx\n"],
        ];
    }

    #[DataProvider('valueProvider')]
    public function testValue(string $html, string $source): void
    {
        foreach (["\n", "\r\n", "\r", '&#10;', '&#13;'] as $end) {
            $this->assertImport(str_replace('@', $end, $html), $source);
        }
    }

    public function testReportsEachValueOnceAndNoValueThatReadsWithoutItsLineBreak(): void
    {
        $this->assertImport(
            "<p>x <span data-a=\"a\nb\" data-b=\"c\n\nd\">t</span></p>",
            "x [t]{data-a=\"a b\" data-b=\"c  d\"}\n",
            [self::HINT, self::HINT],
        );
        $this->assertImport("<h1 id=\"a\nb\" data-carve-generated-id>H</h1>", "= H\n", []);
        $this->assertImport("<p class=\"a\nb\">x</p>", "{.a .b}\nx\n", []);
        $this->assertImport("<p>x <img src=\"/o\" alt=\"a\nb\"></p>", "x ![a\nb](/o)\n", []);
        $range = Carve::importDocument("<p><span class=\"comment-start\" data-comment-id=\"a\nb\">c</span>x"
            . "<span class=\"comment-end\" data-comment-id=\"a\nb\"></span></p>", ...Opts::import(['from' => 'html']));
        $this->assertNotContains(self::HINT, $range->codes());
    }

    public function testReportsAValueThatTheSearchForARangeEndReadsFirst(): void
    {
        $result = Carve::importDocument('<p><span class="comment-start" data-comment-id="1">c</span>x'
            . "<span class=\"comment-end\" data-comment-id=\"1\"></span> <span title=\"a\nb\"></span>"
            . "<img src=\"/o\" alt=\"t\" title=\"c\nd\"></p>", ...Opts::import(['from' => 'html']));

        $this->assertStringContainsString('title="a b"', $result->source);
        $this->assertCount(2, array_keys($result->codes(), self::HINT, true));
        $this->assertNotContains('field-unspellable', $result->codes());
    }

    /**
     * @return array<array{string, string}>
     */
    public static function titleProvider(): array
    {
        return [
            ['x [t](/o "a@b")', "x [t](/o \"a b\")\n"],
            ['x ![t](/o "a@b")', "x ![t](/o \"a b\")\n"],
            ['[t](/o (a@b))', "[t](/o \"a b\")\n"],
            ['> [t](/o "a@> b")', "> [t](/o \"a b\")\n"],
            ['- [t](/o "a@  b")', "- [t](/o \"a b\")\n"],
            ["[l]: /u \"a@b\"\n\n[l]", "[l](/u \"a b\")\n"],
            ['x [t](/o "a&#10;b")', "x [t](/o \"a b\")\n"],
        ];
    }

    #[DataProvider('titleProvider')]
    public function testMarkdownTitle(string $input, string $source): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            foreach (["\n", "\r\n", "\r"] as $end) {
                $result = Carve::importDocument(str_replace('@', $end, $input), ...Opts::import(['from' => $from]));
                $codes = array_filter($result->codes(), static fn (string $code): bool => !str_starts_with($code, 'markdown-'));

                $this->assertSame($source, $result->source, $input);
                $this->assertSame([self::HINT], array_values($codes), $input);
                $this->assertNotNull($result->tree);
                $this->assertSame(Carve::render($result->source), Carve::render($result->tree));
            }
        }
    }

    public function testDjotReadsTheLineBreakAsASpaceItself(): void
    {
        $this->assertImport("x [t](/o){title=\"a\nb\"}", "x [t](/o \"a b\")\n", [], 'djot');
    }
}
